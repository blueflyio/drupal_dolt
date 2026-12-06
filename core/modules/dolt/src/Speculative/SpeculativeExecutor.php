<?php

declare(strict_types=1);

namespace Drupal\dolt\Speculative;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\dolt\VersionControl\VersionControlInterface;

/**
 * Runs site writes on a throwaway Dolt branch and merges them on approval.
 *
 * A caller, such as a tool runner, passes an ExecutionContext. Work runs on
 * the context's branch: the site's own connection is switched to the
 * branch-qualified database for the duration of the work, so entity, config
 * and every other storage that uses the database service write to the branch
 * without knowing it. Each step is committed with its span id in the commit
 * message, so it can be read back AS OF that step, or re-run from it on a new
 * branch.
 *
 * Approve merges the branch into main and deletes it; reject deletes it.
 * Both are recorded in the branch ledger. Approving the same branch head
 * twice merges once (at-most-once for site data). Side effects outside the
 * database, such as sent mail or HTTP calls, are not versioned and are not
 * undone by a reject.
 */
class SpeculativeExecutor {

  public function __construct(
    protected VersionControlInterface $versionControl,
    protected Connection $connection,
    protected BranchLedger $ledger,
    protected MemoryCacheInterface $entityMemoryCache,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Runs work on the context's branch and commits it as one step.
   *
   * @param \Drupal\dolt\Speculative\ExecutionContext $context
   *   The execution context; its branch is created from main if missing.
   * @param string $label
   *   A short description of the step, used in the commit message.
   * @param callable $work
   *   The work. Its return value is returned in the result.
   *
   * @return \Drupal\dolt\Speculative\SpeculativeResult
   *   The result, with the row-level diff of this step.
   */
  public function run(ExecutionContext $context, string $label, callable $work): SpeculativeResult {
    $branch = $context->branch();
    if (!isset($this->versionControl->branches()[$branch])) {
      $base = $this->versionControl->commit('Snapshot before ' . $branch);
      $this->versionControl->createBranch($branch, $base);
    }
    $before = $this->versionControl->hashOf($branch);
    $result = $this->onBranch($branch, $work);
    $commit = $this->versionControl->commit($context->commitTag() . ' ' . $label, $branch);
    $diff = $commit === $before ? ['tables' => [], 'rows' => []] : $this->versionControl->diff($before, $commit);
    return new SpeculativeResult($context, $branch, $before, $commit, $result, $diff);
  }

  /**
   * Returns the diff of everything on a branch since it left main.
   */
  public function diff(string $branch): array {
    return $this->versionControl->diff($this->mergeBase($branch), $branch);
  }

  /**
   * Merges a branch into main, records it and deletes the branch.
   *
   * @param string $branch
   *   The branch.
   * @param string $note
   *   An optional reviewer note for the ledger.
   *
   * @return array
   *   The ledger record.
   *
   * @throws \Drupal\dolt\VersionControl\MergeConflictException
   *   When the branch conflicts with main. The branch is kept.
   */
  public function approve(string $branch, string $note = ''): array {
    $head = $this->versionControl->hashOf($branch);
    if ($record = $this->ledger->find($branch, $head)) {
      return $record;
    }
    $base = $this->mergeBase($branch);
    $diff = $this->versionControl->diff($base, $head);
    $merge = $this->mergeOnce($branch, $base, $head);
    $this->resetCaches(TRUE);
    $record = $this->ledger->record($branch, 'merged', [
      'trace_id' => $this->traceIdOf($branch),
      'base_commit' => $base,
      'head_commit' => $head,
      'merge_commit' => $merge,
      'label' => $this->lastStepLabel($branch),
      'note' => $note,
      'diff' => $diff,
    ]);
    $this->versionControl->commit("Ledger: merged $branch");
    $this->versionControl->deleteBranch($branch);
    return $record;
  }

  /**
   * Merges a branch head into main unless main already contains it.
   *
   * Merging is idempotent on data: a head that is already an ancestor of
   * main (because an earlier approve merged it and then failed before
   * cleaning up, or because two approvals raced) is not merged again. So a
   * branch's changes reach main at most once. Side effects outside the
   * database are out of scope.
   *
   * @return string
   *   The main head after the merge.
   */
  protected function mergeOnce(string $branch, string $base, string $head): string {
    if ($base === $head) {
      return $this->versionControl->hashOf(VersionControlInterface::MAIN_BRANCH);
    }
    return $this->versionControl->merge($branch, VersionControlInterface::MAIN_BRANCH, "Merge $branch");
  }

  /**
   * Drops a branch without merging, and records the rejection.
   *
   * @return array
   *   The ledger record.
   */
  public function reject(string $branch, string $note = ''): array {
    $head = $this->versionControl->hashOf($branch);
    if ($record = $this->ledger->find($branch, $head)) {
      return $record;
    }
    $base = $this->mergeBase($branch);
    $record = $this->ledger->record($branch, 'rejected', [
      'trace_id' => $this->traceIdOf($branch),
      'base_commit' => $base,
      'head_commit' => $head,
      'label' => $this->lastStepLabel($branch),
      'note' => $note,
      'diff' => $this->versionControl->diff($base, $head),
    ]);
    $this->versionControl->commit("Ledger: rejected $branch");
    $this->versionControl->deleteBranch($branch);
    return $record;
  }

  /**
   * Returns the step commits on a branch and not on main, keyed by span id.
   *
   * Steps are ordered oldest first.
   *
   * @return string[]
   *   Commit hashes keyed by span id.
   */
  public function steps(string $branch): array {
    $steps = [];
    // Only commits not on main: the steps of this branch, including steps it
    // inherited from a branch it was replayed from. Newest first.
    $log = $this->connection
      ->query('SELECT [commit_hash], [message] FROM DOLT_LOG(:range)', [':range' => VersionControlInterface::MAIN_BRANCH . '..' . $branch])
      ->fetchAllKeyed();
    foreach (array_reverse($log, TRUE) as $hash => $message) {
      if (preg_match('/^\[span:([0-9a-f]{16})\]/', $message, $m)) {
        $steps[$m[1]] = $hash;
      }
    }
    return $steps;
  }

  /**
   * Reads rows of a table as they were at a commit or step.
   *
   * @param string $ref
   *   A commit hash, branch or other Dolt ref.
   * @param string $table
   *   The unprefixed table name.
   * @param array $conditions
   *   Column values the rows must equal.
   */
  public function readAsOf(string $ref, string $table, array $conditions = []): array {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
      throw new \InvalidArgumentException('Invalid table name.');
    }
    $sql = 'SELECT * FROM {' . $table . '} AS OF :ref';
    $args = [':ref' => $ref];
    $where = [];
    $i = 0;
    foreach ($conditions as $column => $value) {
      if (!preg_match('/^[A-Za-z0-9_]+$/', (string) $column)) {
        throw new \InvalidArgumentException('Invalid column name.');
      }
      $where[] = "[$column] = :c$i";
      $args[":c$i"] = $value;
      $i++;
    }
    if ($where) {
      $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    return $this->connection->query($sql, $args)->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Creates a new branch to re-run a recorded step.
   *
   * The new branch starts at the commit before the step, so running the
   * step's work again in the returned context replays it from that state.
   *
   * @param string $branch
   *   The branch holding the step.
   * @param string $spanId
   *   The span id of the step to re-run.
   *
   * @return \Drupal\dolt\Speculative\ExecutionContext
   *   A new context, on a new branch, positioned before the step.
   */
  public function replayFrom(string $branch, string $spanId): ExecutionContext {
    $steps = $this->steps($branch);
    if (!isset($steps[$spanId])) {
      throw new \InvalidArgumentException("No step $spanId on $branch.");
    }
    $context = ExecutionContext::create();
    $this->versionControl->createBranch($context->branch(), $this->versionControl->hashOf($steps[$spanId] . '~1'));
    return $context;
  }

  /**
   * Runs work with the site's connection switched to a branch.
   *
   * @param string $branch
   *   The branch. It must exist.
   * @param callable $work
   *   The work to run.
   *
   * @return mixed
   *   What the work returned.
   */
  public function onBranch(string $branch, callable $work): mixed {
    if ($this->connection->inTransaction()) {
      throw new \LogicException('Cannot switch Dolt branches inside a transaction.');
    }
    // Validates the branch name and makes sure it exists.
    $this->versionControl->branchConnection($branch);
    $database = $this->databaseName();
    $this->connection->query('USE ' . $this->quoteDatabase($database . '/' . $branch));
    $this->resetCaches(FALSE);
    try {
      return $work();
    }
    finally {
      $this->connection->query('USE ' . $this->quoteDatabase($database));
      $this->resetCaches(FALSE);
    }
  }

  /**
   * Returns the commit a branch forked from main at.
   */
  protected function mergeBase(string $branch): string {
    return (string) $this->connection->query('SELECT DOLT_MERGE_BASE(:main, :branch)', [':main' => VersionControlInterface::MAIN_BRANCH, ':branch' => $branch])->fetchField();
  }

  /**
   * Returns the trace id a branch name was derived from, if any.
   */
  protected function traceIdOf(string $branch): string {
    return preg_match('/^trace-([0-9a-f]{32})$/', $branch, $m) ? $m[1] : '';
  }

  /**
   * Returns the label of the newest step on a branch.
   */
  protected function lastStepLabel(string $branch): string {
    $log = $this->versionControl->branchConnection($branch)
      ->query('SELECT [message] FROM [dolt_log] LIMIT 200')
      ->fetchCol();
    foreach ($log as $message) {
      if (preg_match('/^\[span:[0-9a-f]{16}\]\s*(.*)$/s', $message, $m)) {
        return trim($m[1]);
      }
    }
    return '';
  }

  /**
   * Drops in-memory state that may belong to another branch.
   *
   * @param bool $persistent
   *   Also empty the persistent cache bins, after main changed under them.
   */
  protected function resetCaches(bool $persistent): void {
    $this->entityMemoryCache->deleteAll();
    $this->configFactory->reset();
    if ($persistent) {
      foreach (Cache::getBins() as $bin) {
        $bin->deleteAll();
      }
    }
  }

  /**
   * Quotes a database name that may contain a branch qualifier.
   *
   * Connection::escapeDatabase() strips '/' and '-', which branch-qualified
   * names need. Backticks quote identifiers in every MySQL SQL mode.
   */
  protected function quoteDatabase(string $database): string {
    if (str_contains($database, '`')) {
      throw new \InvalidArgumentException('Invalid database name.');
    }
    return '`' . $database . '`';
  }

  /**
   * Returns the database name without any branch qualifier.
   */
  protected function databaseName(): string {
    return explode('/', (string) $this->connection->getConnectionOptions()['database'], 2)[0];
  }

}
