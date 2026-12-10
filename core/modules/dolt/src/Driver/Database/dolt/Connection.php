<?php

declare(strict_types=1);

namespace Drupal\dolt\Driver\Database\dolt;

use Drupal\mysql\Driver\Database\mysql\Connection as MysqlConnection;

/**
 * Dolt implementation of \Drupal\Core\Database\Connection.
 *
 * Dolt speaks the MySQL wire protocol, so this driver reuses the core MySQL
 * driver and overrides only what Dolt does differently.
 *
 * A connection may name a Dolt branch with the 'branch' connection option.
 * The connection then opens the branch-qualified database "<database>/<branch>"
 * so every query on it reads and writes that branch, without changing the
 * session state of any other connection.
 */
class Connection extends MysqlConnection {

  /**
   * Pattern a branch name must match to be used in a connection.
   */
  const BRANCH_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';

  /**
   * {@inheritdoc}
   */
  public static function open(#[\SensitiveParameter] array &$connection_options = []) {
    if (!empty($connection_options['branch'])) {
      static::assertValidBranchName($connection_options['branch']);
      if (!empty($connection_options['database']) && !str_contains($connection_options['database'], '/')) {
        $connection_options['database'] .= '/' . $connection_options['branch'];
      }
    }
    return parent::open($connection_options);
  }

  /**
   * {@inheritdoc}
   */
  public function driver() {
    return 'dolt';
  }

  /**
   * {@inheritdoc}
   *
   * Dolt does not accept a storage engine clause on temporary tables.
   */
  public function queryTemporary($query, array $args = [], array $options = []) {
    $tablename = 'db_temporary_' . bin2hex(random_bytes(12));
    $this->query('CREATE TEMPORARY TABLE {' . $tablename . '} ' . $query, $args, $options);
    return $tablename;
  }

  /**
   * {@inheritdoc}
   */
  public function isMariaDb(): bool {
    return FALSE;
  }

  /**
   * Returns the version of the Dolt engine, as opposed to its MySQL version.
   */
  public function doltVersion(): string {
    return (string) $this->query('SELECT DOLT_VERSION()')->fetchField();
  }

  /**
   * Returns the branch this connection reads and writes.
   */
  public function activeBranch(): string {
    return (string) $this->query('SELECT ACTIVE_BRANCH()')->fetchField();
  }

  /**
   * Throws if a name cannot be used as a Dolt branch in a connection.
   *
   * @param string $branch
   *   The branch name.
   *
   * @throws \InvalidArgumentException
   */
  public static function assertValidBranchName(string $branch): void {
    if (!preg_match(static::BRANCH_NAME_PATTERN, $branch) || str_contains($branch, '..') || str_ends_with($branch, '.lock')) {
      throw new \InvalidArgumentException(sprintf('Invalid Dolt branch name "%s".', $branch));
    }
  }

}
