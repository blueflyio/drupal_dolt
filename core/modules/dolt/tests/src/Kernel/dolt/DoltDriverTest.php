<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Core\Database\Database;
use Drupal\dolt\Driver\Database\dolt\Connection;
use Drupal\KernelTests\Core\Database\DriverSpecificKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what the Dolt driver adds to the MySQL driver.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class DoltDriverTest extends DriverSpecificKernelTestBase {

  /**
   * Tests the driver identity and the engine information it exposes.
   */
  public function testDriver(): void {
    $this->assertInstanceOf(Connection::class, $this->connection);
    $this->assertSame('dolt', $this->connection->driver());
    $this->assertSame('mysql', $this->connection->databaseType());
    $this->assertFalse($this->connection->isMariaDb());
    $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', $this->connection->doltVersion());
    $this->assertSame('main', $this->connection->activeBranch());
  }

  /**
   * Tests that the 'branch' connection option opens a branch-scoped database.
   */
  public function testBranchOption(): void {
    $branch = 'test-driver-' . bin2hex(random_bytes(4));
    $this->connection->query('CALL DOLT_BRANCH(:branch)', [':branch' => $branch]);
    try {
      $options = $this->connection->getConnectionOptions();
      $options['branch'] = $branch;
      Database::addConnectionInfo('dolt_branch_test', 'default', $options);
      $branchConnection = Database::getConnection('default', 'dolt_branch_test');
      $this->assertSame($branch, $branchConnection->activeBranch());
      $this->assertSame('main', $this->connection->activeBranch());
      Database::removeConnection('dolt_branch_test');
    }
    finally {
      $this->connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $branch]);
    }
  }

  /**
   * Tests that invalid branch names are refused before connecting.
   */
  public function testInvalidBranchName(): void {
    $this->expectException(\InvalidArgumentException::class);
    $options = $this->connection->getConnectionOptions();
    $options['branch'] = 'bad`name';
    Connection::open($options);
  }

}
