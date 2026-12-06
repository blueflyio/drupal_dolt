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
 * message.
 *
 * Approve merges the branch into main and deletes it; reject deletes it.
 */
class SpeculativeExecutor {

  public function __construct(
    protected VersionControlInterface $versionControl,
    protected Connection $connection,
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
   * Merges a branch into main and deletes the branch.
   *
   * @param string $branch
   *   The branch.
   * @param string $note
   *   An optional reviewer note.
   *
   * @return array
   *   A record of the decision.
   *
   * @throws \Drupal\dolt\VersionControl\MergeConflictException
   *   When the branch conflicts with main. The branch is kept.
   */
  public function approve(string $branch, string $note = ''): array {
    $head = $this->versionControl->hashOf($branch);
    $base = $this->mergeBase($branch);
    $diff = $this->versionControl->diff($base, $head);
    $merge = $this->versionControl->merge($branch, VersionControlInterface::MAIN_BRANCH, "Merge $branch");
    $this->resetCaches(TRUE);
    $record = [
      'branch' => $branch,
      'status' => 'merged',
      'trace_id' => $this->traceIdOf($branch),
      'base_commit' => $base,
      'head_commit' => $head,
      'merge_commit' => $merge,
      'label' => $this->lastStepLabel($branch),
      'note' => $note,
      'diff' => $diff,
    ];
    $this->versionControl->deleteBranch($branch);
    return $record;
  }

  /**
   * Drops a branch without merging.
   *
   * @return array
   *   A record of the decision.
   */
  public function reject(string $branch, string $note = ''): array {
    $head = $this->versionControl->hashOf($branch);
    $base = $this->mergeBase($branch);
    $record = [
      'branch' => $branch,
      'status' => 'rejected',
      'trace_id' => $this->traceIdOf($branch),
      'base_commit' => $base,
      'head_commit' => $head,
      'label' => $this->lastStepLabel($branch),
      'note' => $note,
      'diff' => $this->versionControl->diff($base, $head),
    ];
    $this->versionControl->deleteBranch($branch);
    return $record;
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
