<?php

declare(strict_types=1);

namespace Drupal\dolt\VersionControl;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\dolt\Driver\Database\dolt\Connection as DoltConnection;

/**
 * Version control for a Drupal site stored in Dolt, through Dolt's SQL API.
 *
 * Every operation runs on a branch-scoped connection: a separate connection
 * key whose database is "<database>/<branch>". Nothing here calls
 * DOLT_CHECKOUT, so no branch state leaks into the site's own connection or
 * survives the request.
 */
class DoltVersionControl implements VersionControlInterface {

  /**
   * Unprefixed table name patterns that are never committed.
   *
   * These hold cache, lock, queue, session and flood data. Rebuilding them is
   * always correct, so versioning them would only produce merge conflicts.
   * Sites that need them shared across branches should move these bins to
   * Redis or Valkey instead.
   */
  const IGNORED_TABLE_PATTERNS = [
    'cache_*',
    'cachetags',
    'semaphore',
    'queue',
    'sessions',
    'flood',
  ];

  /**
   * Connection keys opened by this service, keyed by branch.
   *
   * @var string[]
   */
  protected array $keys = [];

  /**
   * Constructs a DoltVersionControl.
   *
   * @param \Drupal\Core\Database\Connection $connection
   *   The site's database connection; it must use the dolt driver.
   */
  public function __construct(protected Connection $connection) {
    if ($connection->driver() !== 'dolt') {
      throw new \LogicException('Dolt version control needs a connection that uses the dolt driver.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function branchConnectionKey(string $branch): string {
    DoltConnection::assertValidBranchName($branch);
    return $this->connection->getKey() . '__dolt__' . $branch;
  }

  /**
   * {@inheritdoc}
   */
  public function branchConnection(string $branch): Connection {
    $key = $this->branchConnectionKey($branch);
    $target = $this->connection->getTarget();
    if (!isset(Database::getAllConnectionInfo()[$key][$target])) {
      $options = $this->connection->getConnectionOptions();
      $options['database'] = $this->databaseName();
      $options['branch'] = $branch;
      Database::addConnectionInfo($key, $target, $options);
      $this->keys[$branch] = $key;
    }
    return Database::getConnection($target, $key);
  }

  /**
   * {@inheritdoc}
   */
  public function branches(): array {
    return $this->connection->query('SELECT [name], [hash] FROM [dolt_branches] ORDER BY [name]')->fetchAllKeyed();
  }

  /**
   * {@inheritdoc}
   */
  public function createBranch(string $branch, ?string $from = NULL): string {
    DoltConnection::assertValidBranchName($branch);
    $from ??= self::MAIN_BRANCH;
    $this->connection->query('CALL DOLT_BRANCH(:branch, :from)', [':branch' => $branch, ':from' => $from]);
    return $this->hashOf($branch);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteBranch(string $branch): void {
    DoltConnection::assertValidBranchName($branch);
    if ($branch === self::MAIN_BRANCH) {
      throw new \InvalidArgumentException('The main branch cannot be deleted.');
    }
    $this->closeBranchConnection($branch);
    $this->connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $branch]);
  }

  /**
   * {@inheritdoc}
   */
  public function commit(string $message, string $branch = self::MAIN_BRANCH, ?string $author = NULL): string {
    $this->ensureIgnored();
    $connection = $this->branchConnection($branch);
    $connection->query("CALL DOLT_ADD('-A')");
    $staged = (int) $connection->query('SELECT COUNT(*) FROM [dolt_status] WHERE [staged] = 1')->fetchField();
    if ($staged === 0) {
      return $this->hashOf($branch);
    }
    $args = [':message' => $message];
    $sql = "CALL DOLT_COMMIT('-m', :message";
    if ($author !== NULL) {
      $sql .= ", '--author', :author";
      $args[':author'] = $author;
    }
    $connection->query($sql . ')', $args);
    return $this->hashOf($branch);
  }

  /**
   * {@inheritdoc}
   */
  public function hashOf(string $ref): string {
    return (string) $this->connection->query('SELECT HASHOF(:ref)', [':ref' => $ref])->fetchField();
  }

  /**
   * {@inheritdoc}
   */
  public function diff(string $from, string $to, ?array $tables = NULL): array {
    $prefix = $this->connection->getPrefix();
    $summary = $this->connection->query('SELECT * FROM DOLT_DIFF_SUMMARY(:from, :to)', [':from' => $from, ':to' => $to])->fetchAll(\PDO::FETCH_ASSOC);
    $changed = [];
    foreach ($summary as $row) {
      $name = $row['to_table_name'] ?: $row['from_table_name'];
      if (!$row['data_change'] || ($prefix !== '' && !str_starts_with($name, $prefix))) {
        continue;
      }
      $unprefixed = substr($name, strlen($prefix));
      if ($tables === NULL || in_array($unprefixed, $tables, TRUE)) {
        $changed[$unprefixed] = $name;
      }
    }
    ksort($changed);
    $rows = [];
    foreach ($changed as $table => $physical) {
      $result = $this->connection->query('SELECT * FROM DOLT_DIFF(:from, :to, :table)', [':from' => $from, ':to' => $to, ':table' => $physical]);
      foreach ($result->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $rows[] = $table === 'config' ? ConfigDiff::fromDiffRow($row) : ['table' => $table] + array_filter($row, static fn ($value) => $value !== NULL);
      }
    }
    return ['tables' => array_keys($changed), 'rows' => $rows];
  }

  /**
   * {@inheritdoc}
   */
  public function merge(string $source, string $target = self::MAIN_BRANCH, string $message = ''): string {
    DoltConnection::assertValidBranchName($source);
    $connection = $this->branchConnection($target);
    $message = $message !== '' ? $message : "Merge branch '$source' into '$target'";
    try {
      $result = $connection->query("CALL DOLT_MERGE(:source, '--no-ff', '-m', :message)", [':source' => $source, ':message' => $message])->fetchAssoc();
    }
    catch (\Exception $e) {
      $this->abortMerge($connection);
      throw new MergeConflictException("Merging '$source' into '$target' failed: " . $e->getMessage(), $source, $target, 0, $e);
    }
    $conflicts = (int) ($result['conflicts'] ?? 0);
    if ($conflicts > 0) {
      $this->abortMerge($connection);
      throw new MergeConflictException("Merging '$source' into '$target' has $conflicts conflicting table(s).", $source, $target, $conflicts);
    }
    return $this->hashOf($target);
  }

  /**
   * {@inheritdoc}
   */
  public function rollback(string $commit, string $branch = self::MAIN_BRANCH): void {
    $this->branchConnection($branch)->query("CALL DOLT_RESET('--hard', :commit)", [':commit' => $commit]);
  }

  /**
   * {@inheritdoc}
   */
  public function ensureIgnored(): array {
    $prefix = $this->connection->getPrefix();
    $patterns = array_map(static fn (string $pattern) => $prefix . $pattern, self::IGNORED_TABLE_PATTERNS);
    $existing = $this->connection->query('SELECT [pattern] FROM [dolt_ignore]')->fetchCol();
    foreach (array_diff($patterns, $existing) as $pattern) {
      $this->connection->query('INSERT INTO [dolt_ignore] ([pattern], [ignored]) VALUES (:pattern, 1)', [':pattern' => $pattern]);
    }
    return $patterns;
  }

  /**
   * Returns the database name without any branch qualifier.
   */
  protected function databaseName(): string {
    $database = (string) $this->connection->getConnectionOptions()['database'];
    return explode('/', $database, 2)[0];
  }

  /**
   * Closes and forgets the connection registered for a branch.
   */
  protected function closeBranchConnection(string $branch): void {
    $key = $this->branchConnectionKey($branch);
    if (isset(Database::getAllConnectionInfo()[$key])) {
      Database::removeConnection($key);
    }
    unset($this->keys[$branch]);
  }

  /**
   * Aborts a merge in progress, if there is one.
   */
  protected function abortMerge(Connection $connection): void {
    try {
      $connection->query("CALL DOLT_MERGE('--abort')");
    }
    catch (\Exception) {
      // No merge in progress: the failed merge left nothing to abort.
    }
  }

}
