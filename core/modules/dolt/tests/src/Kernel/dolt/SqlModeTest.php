<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Tests\mysql\Kernel\mysql\SqlModeTest as BaseMySqlTest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs the MySQL driver's SqlModeTest against the Dolt driver.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class SqlModeTest extends BaseMySqlTest {

  /**
   * {@inheritdoc}
   */
  protected function getDatabaseConnectionInfo() {
    $info = parent::getDatabaseConnectionInfo();

    // The parent sets an empty SQL mode only for the 'mysql' driver, so on
    // the 'dolt' driver the connection keeps ANSI_QUOTES and the test's
    // backtick assertion cannot hold. Apply the same test-only override here.
    if ($info['default']['driver'] === 'dolt') {
      $info['default']['init_commands']['sql_mode'] = "SET sql_mode = ''";
    }

    return $info;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Put the Dolt session back on Drupal's default SQL mode, also when the
    // test failed, so nothing after it runs with the test-only override.
    if (isset($this->connection) && $this->connection->driver() === 'dolt') {
      $this->connection->query("SET sql_mode = 'ANSI,TRADITIONAL'");
    }
    parent::tearDown();
  }

}
