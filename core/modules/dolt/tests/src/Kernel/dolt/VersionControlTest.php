<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\dolt\VersionControl\DoltVersionControl;
use Drupal\dolt\VersionControl\MergeConflictException;
use Drupal\dolt\VersionControl\VersionControlInterface;
use Drupal\KernelTests\Core\Database\DriverSpecificKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests branch, commit, diff, merge and rollback through the Dolt service.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class VersionControlTest extends DriverSpecificKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'dolt'];

  /**
   * The version control service.
   */
  protected VersionControlInterface $vc;

  /**
   * Branches created by the test, deleted on tear down.
   *
   * @var string[]
   */
  protected array $branches = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->connection->schema()->createTable('dolt_test_item', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'label' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $this->connection->insert('dolt_test_item')->fields(['id' => 1, 'label' => 'one'])->execute();
    $this->vc = $this->container->get('dolt.version_control');
    $this->vc->commit('Test baseline');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // setUp() skips early on other drivers, before $vc is set.
    foreach (isset($this->vc) ? $this->branches : [] as $branch) {
      try {
        $this->vc->deleteBranch($branch);
      }
      catch (\Exception) {
        // Already deleted by the test.
      }
    }
    parent::tearDown();
  }

  /**
   * Returns a branch name unique to this test run.
   */
  protected function branchName(string $suffix): string {
    $branch = 'test-' . substr($this->databasePrefix, 4) . '-' . $suffix;
    $this->branches[] = $branch;
    return $branch;
  }

  /**
   * Tests that content and config written on a branch merge together.
   */
  public function testBranchCommitDiffMerge(): void {
    $branch = $this->branchName('proposal');
    $base = $this->vc->createBranch($branch);
    $this->assertArrayHasKey($branch, $this->vc->branches());
    $this->assertSame($base, $this->vc->hashOf('main'));

    // Write content and config on the branch-scoped connection only.
    $branchConnection = $this->vc->branchConnection($branch);
    $this->assertSame($branch, $branchConnection->activeBranch());
    $this->assertSame('main', $this->connection->activeBranch());
    $branchConnection->update('dolt_test_item')->fields(['label' => 'uno'])->condition('id', 1)->execute();
    $data = unserialize($branchConnection->select('config', 'c')->fields('c', ['data'])->condition('name', 'system.site')->execute()->fetchField(), ['allowed_classes' => FALSE]);
    $data['name'] = 'Proposed name';
    $branchConnection->update('config')->fields(['data' => serialize($data)])->condition('collection', '')->condition('name', 'system.site')->execute();
    $head = $this->vc->commit('Proposal', $branch, 'Test <test@example.com>');
    $this->assertNotSame($base, $head);

    // Main is untouched until the merge.
    $this->assertSame('one', $this->connection->query('SELECT [label] FROM {dolt_test_item} WHERE [id] = 1')->fetchField());

    // One diff covers content and config.
    $diff = $this->vc->diff($base, $head);
    $this->assertSame(['config', 'dolt_test_item'], $diff['tables']);
    $rows = array_column($diff['rows'], NULL, 'table');
    $this->assertSame('uno', $rows['dolt_test_item']['to_label']);
    $this->assertSame('one', $rows['dolt_test_item']['from_label']);
    $this->assertSame('system.site', $rows['config']['name']);
    $this->assertSame('Proposed name', $rows['config']['changes']['name']['to']);
    $this->assertSame(['dolt_test_item'], $this->vc->diff($base, $head, ['dolt_test_item'])['tables']);

    $merged = $this->vc->merge($branch, 'main', 'Merge proposal');
    $this->assertSame($merged, $this->vc->hashOf('main'));
    $this->assertSame('uno', $this->connection->query('SELECT [label] FROM {dolt_test_item} WHERE [id] = 1')->fetchField());
    $data = unserialize($this->connection->query("SELECT [data] FROM {config} WHERE [collection] = '' AND [name] = 'system.site'")->fetchField(), ['allowed_classes' => FALSE]);
    $this->assertSame('Proposed name', $data['name']);
  }

  /**
   * Tests that a conflicting merge is aborted and reported.
   */
  public function testMergeConflict(): void {
    $branch = $this->branchName('conflict');
    $this->vc->createBranch($branch);
    $this->vc->branchConnection($branch)->update('dolt_test_item')->fields(['label' => 'branch'])->condition('id', 1)->execute();
    $this->vc->commit('Branch change', $branch);
    $this->connection->update('dolt_test_item')->fields(['label' => 'main'])->condition('id', 1)->execute();
    $mainHead = $this->vc->commit('Main change');

    try {
      $this->vc->merge($branch);
      $this->fail('A conflicting merge must throw.');
    }
    catch (MergeConflictException $e) {
      $this->assertSame($branch, $e->source);
      $this->assertSame('main', $e->target);
    }
    $this->assertSame($mainHead, $this->vc->hashOf('main'));
    $this->assertSame('main', $this->connection->query('SELECT [label] FROM {dolt_test_item} WHERE [id] = 1')->fetchField());
  }

  /**
   * Tests rolling a branch back to an earlier commit.
   */
  public function testRollback(): void {
    $before = $this->vc->hashOf('main');
    $this->connection->insert('dolt_test_item')->fields(['id' => 2, 'label' => 'two'])->execute();
    $after = $this->vc->commit('Add two');
    $this->assertNotSame($before, $after);
    $this->connection->insert('dolt_test_item')->fields(['id' => 3, 'label' => 'uncommitted'])->execute();

    $this->vc->rollback($before);
    $this->assertSame($before, $this->vc->hashOf('main'));
    $this->assertSame(['1'], $this->connection->query('SELECT [id] FROM {dolt_test_item} ORDER BY [id]')->fetchCol());
  }

  /**
   * Tests that cache, lock, queue and session tables are never committed.
   */
  public function testEphemeralTablesIgnored(): void {
    $patterns = $this->vc->ensureIgnored();
    $prefix = $this->connection->getPrefix();
    foreach (DoltVersionControl::IGNORED_TABLE_PATTERNS as $pattern) {
      $this->assertContains($prefix . $pattern, $patterns);
    }
    $this->container->get('cache.default')->set('dolt_test', 'value');
    $this->container->get('lock')->acquire('dolt_test');
    $before = $this->vc->hashOf('main');
    $this->assertSame($before, $this->vc->commit('Only ephemeral writes'));
    $this->assertTrue($this->connection->schema()->tableExists('cache_default'));
  }

  /**
   * Tests that branch names are validated before they reach SQL.
   */
  public function testInvalidBranchName(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->vc->createBranch("x'); DROP TABLE users; --");
  }

}
