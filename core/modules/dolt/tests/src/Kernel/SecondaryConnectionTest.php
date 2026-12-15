<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Dolt as a second database next to the site's primary database.
 *
 * Uses Drupal's existing named-connection API only: the site keeps its
 * primary database, and a 'dolt' connection key points at a Dolt sql-server.
 * One explicit write and one readback on test data, nothing mirrored on save.
 *
 * Set DOLT_SECONDARY_DB to a database URL, for example
 * dolt://root@127.0.0.1:3307/drupal?module=dolt, to run it.
 */
#[Group('dolt-secondary')]
#[RunTestsInSeparateProcesses]
class SecondaryConnectionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The disposable table name on the secondary database.
   */
  protected string $table;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $url = getenv('DOLT_SECONDARY_DB');
    if (!$url) {
      $this->markTestSkipped('DOLT_SECONDARY_DB is not set.');
    }
    Database::addConnectionInfo('dolt', 'default', Database::convertDbUrlToConnectionInfo($url));
    $this->table = 'fork_you_secondary_' . substr($this->databasePrefix, 4);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->table) && Database::getConnectionInfo('dolt')) {
      Database::getConnection('default', 'dolt')->schema()->dropTable($this->table);
      Database::closeConnection('default', 'dolt');
      Database::removeConnection('dolt');
    }
    parent::tearDown();
  }

  /**
   * Writes one row through the 'dolt' connection and reads it back.
   */
  public function testWriteAndReadBack(): void {
    $primary = Database::getConnection();
    $dolt = Database::getConnection('default', 'dolt');
    $this->assertNotSame('dolt', $primary->driver(), 'The site stays on its primary database.');
    $this->assertSame('dolt', $dolt->driver());

    $dolt->schema()->createTable($this->table, [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'label' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $dolt->insert($this->table)->fields(['id' => 1, 'label' => 'Fork You'])->execute();

    $this->assertSame('Fork You', $dolt->select($this->table, 't')->fields('t', ['label'])->condition('id', 1)->execute()->fetchField());
    $this->assertFalse($primary->schema()->tableExists($this->table), 'Nothing was written to the primary database.');
  }

}
