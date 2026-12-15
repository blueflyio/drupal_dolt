<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\KernelTests\Core\Database\DriverSpecificKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Spike: can one transaction commit to two databases on one Dolt server?
 *
 * Models a Beads database next to the Drupal database on the same
 * sql-server, with the bead id used as the proposal branch name. The answer
 * on Dolt 2.8.0 is no: Dolt refuses to commit a transaction that wrote to
 * more than one database (or more than one branch of the same database), so
 * the two writes must be coordinated by the application, for example by
 * writing the Drupal side first and recording the bead update after the
 * merge succeeded.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class CrossDatabaseTransactionTest extends DriverSpecificKernelTestBase {

  /**
   * The second database, standing in for the Beads database.
   */
  protected string $beads;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->beads = 'beads_' . $this->databasePrefix;
    $this->connection->query('CREATE DATABASE `' . $this->beads . '`');
    $this->connection->query('CREATE TABLE `' . $this->beads . '`.[issues] ([id] VARCHAR(64) PRIMARY KEY, [status] VARCHAR(16))');
    $this->connection->schema()->createTable('proposal', [
      'fields' => ['branch' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE]],
      'primary key' => ['branch'],
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // setUp() skips early on other drivers, before $beads is set.
    if (isset($this->beads)) {
      $this->connection->query('DROP DATABASE IF EXISTS `' . $this->beads . '`');
    }
    parent::tearDown();
  }

  /**
   * Tests that a transaction spanning two databases cannot commit.
   */
  public function testCommitAcrossDatabasesIsRefused(): void {
    $bead = 'hq-' . substr($this->databasePrefix, 4);
    $pdo = $this->connection->getClientConnection();
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO `{$this->beads}`.`issues` VALUES ('$bead', 'in_progress')");
    $pdo->exec('INSERT INTO `' . $this->connection->getPrefix() . "proposal` VALUES ('$bead')");
    try {
      $pdo->commit();
      $committed = TRUE;
    }
    catch (\PDOException $e) {
      $committed = FALSE;
      $this->assertStringContainsString('more than one database', $e->getMessage());
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
    }
    $this->assertFalse($committed, 'Dolt committed one transaction across two databases.');
    $this->assertSame(0, (int) $this->connection->query("SELECT COUNT(*) FROM `{$this->beads}`.[issues]")->fetchField());
    $this->assertSame(0, (int) $this->connection->query('SELECT COUNT(*) FROM {proposal}')->fetchField());
  }

}
