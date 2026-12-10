<?php

declare(strict_types=1);

namespace Drupal\dolt\VersionControl;

use Drupal\Core\Database\Connection;

/**
 * Branch, commit, diff, merge and rollback for a site stored in Dolt.
 *
 * Configuration and content live in the same Dolt database, so one commit
 * versions both, and one merge moves both. Tables matched by the ignore
 * patterns (cache, lock, queue and session data) are never committed, so a
 * merge never carries or overwrites them.
 */
interface VersionControlInterface {

  /**
   * The branch the live site reads and writes.
   */
  const MAIN_BRANCH = 'main';

  /**
   * Returns a connection whose every query runs on the given branch.
   *
   * The connection is registered under its own key, derived from the source
   * connection and the branch, so it never shares session state with the
   * site's default connection.
   *
   * @param string $branch
   *   The branch name. It must exist.
   *
   * @return \Drupal\Core\Database\Connection
   *   A connection to "<database>/<branch>".
   */
  public function branchConnection(string $branch): Connection;

  /**
   * Returns the connection key that maps to a branch.
   */
  public function branchConnectionKey(string $branch): string;

  /**
   * Lists branches with their head commit hashes, keyed by branch name.
   *
   * @return string[]
   *   Commit hashes keyed by branch name.
   */
  public function branches(): array;

  /**
   * Creates a branch.
   *
   * @param string $branch
   *   The new branch name.
   * @param string|null $from
   *   The branch or commit to start from. Defaults to the main branch head.
   *
   * @return string
   *   The commit hash the new branch points at.
   */
  public function createBranch(string $branch, ?string $from = NULL): string;

  /**
   * Deletes a branch, merged or not, and closes its connection.
   */
  public function deleteBranch(string $branch): void;

  /**
   * Commits the working set of a branch: configuration and content together.
   *
   * @param string $message
   *   The commit message.
   * @param string $branch
   *   The branch to commit on.
   * @param string|null $author
   *   Optional author, as "Name <email>".
   *
   * @return string
   *   The new head commit hash of the branch. If nothing changed, the current
   *   head is returned and no commit is made.
   */
  public function commit(string $message, string $branch = self::MAIN_BRANCH, ?string $author = NULL): string;

  /**
   * Returns the commit hash a branch, tag or commit expression resolves to.
   */
  public function hashOf(string $ref): string;

  /**
   * Returns the row-level diff between two refs.
   *
   * Rows of the config table are decoded into changed keys; rows of other
   * tables are returned as Dolt reports them, without NULL columns.
   *
   * @param string $from
   *   The ref to diff from.
   * @param string $to
   *   The ref to diff to.
   * @param string[]|null $tables
   *   Unprefixed table names to limit the diff to, or NULL for all tables.
   *
   * @return array
   *   An array with keys 'tables' (changed table names, unprefixed) and 'rows'
   *   (diff rows, each with a 'table' key).
   */
  public function diff(string $from, string $to, ?array $tables = NULL): array;

  /**
   * Merges a branch into another.
   *
   * @param string $source
   *   The branch to merge.
   * @param string $target
   *   The branch to merge into.
   * @param string $message
   *   The merge commit message.
   *
   * @return string
   *   The new head commit hash of the target branch.
   *
   * @throws \Drupal\dolt\VersionControl\MergeConflictException
   *   When the merge has conflicts. The merge is aborted first.
   */
  public function merge(string $source, string $target = self::MAIN_BRANCH, string $message = ''): string;

  /**
   * Resets a branch, working set included, to a commit.
   *
   * @param string $commit
   *   The commit or ref to reset to.
   * @param string $branch
   *   The branch to reset.
   */
  public function rollback(string $commit, string $branch = self::MAIN_BRANCH): void;

  /**
   * Makes sure ephemeral tables are listed in dolt_ignore.
   *
   * @return string[]
   *   The patterns that are ignored.
   */
  public function ensureIgnored(): array;

}
