<?php

declare(strict_types=1);

namespace Drupal\dolt\Workspace;

use Drupal\dolt\Driver\Database\dolt\Connection as DoltConnection;
use Drupal\dolt\Speculative\SpeculativeExecutor;
use Drupal\dolt\VersionControl\VersionControlInterface;

/**
 * Workspaces stored as Dolt branches.
 *
 * Each workspace id maps to the branch "ws-<id>". Work executed in a
 * workspace writes to its branch at the database level, so every table
 * stages, configuration included, not only revisionable entities. Publishing
 * is a merge into main with conflict detection: a conflicting publish throws
 * and leaves both main and the workspace branch unchanged.
 *
 * The method names mirror \Drupal\workspaces\WorkspaceManagerInterface so the
 * core Workspaces module can delegate to this service for sites on Dolt.
 */
class WorkspaceBranches {

  public function __construct(
    protected VersionControlInterface $versionControl,
    protected SpeculativeExecutor $executor,
  ) {}

  /**
   * Returns the branch that stores a workspace.
   */
  public function branch(string $workspaceId): string {
    $branch = 'ws-' . $workspaceId;
    DoltConnection::assertValidBranchName($branch);
    return $branch;
  }

  /**
   * Creates the workspace branch from main if it does not exist.
   *
   * @return string
   *   The branch name.
   */
  public function ensure(string $workspaceId): string {
    $branch = $this->branch($workspaceId);
    if (!isset($this->versionControl->branches()[$branch])) {
      $this->versionControl->createBranch($branch, $this->versionControl->commit('Snapshot before workspace ' . $workspaceId));
    }
    return $branch;
  }

  /**
   * Executes work in a workspace and commits what it changed.
   *
   * @param string $workspaceId
   *   The workspace id.
   * @param callable $work
   *   The work.
   *
   * @return mixed
   *   What the work returned.
   */
  public function executeInWorkspace(string $workspaceId, callable $work): mixed {
    $branch = $this->ensure($workspaceId);
    $result = $this->executor->onBranch($branch, $work);
    $this->versionControl->commit('Workspace ' . $workspaceId, $branch);
    return $result;
  }

  /**
   * Returns everything the workspace changed since it left main.
   */
  public function diff(string $workspaceId): array {
    return $this->executor->diff($this->branch($workspaceId));
  }

  /**
   * Publishes a workspace: merges its branch into main.
   *
   * @return array
   *   A record of the decision.
   *
   * @throws \Drupal\dolt\VersionControl\MergeConflictException
   *   When the workspace conflicts with main.
   */
  public function publish(string $workspaceId, string $note = ''): array {
    return $this->executor->approve($this->branch($workspaceId), $note);
  }

  /**
   * Discards a workspace without publishing it.
   *
   * @return array
   *   A record of the decision.
   */
  public function discard(string $workspaceId, string $note = ''): array {
    return $this->executor->reject($this->branch($workspaceId), $note);
  }

}
