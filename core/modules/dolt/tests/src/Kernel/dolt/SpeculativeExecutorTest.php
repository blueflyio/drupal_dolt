<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\dolt\Speculative\BranchLedger;
use Drupal\dolt\Speculative\ExecutionContext;
use Drupal\dolt\Speculative\SpeculativeExecutor;
use Drupal\dolt\VersionControl\VersionControlInterface;
use Drupal\KernelTests\Core\Database\DriverSpecificKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests speculative execution, replay and the branch ledger.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class SpeculativeExecutorTest extends DriverSpecificKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'dolt'];

  /**
   * The executor.
   */
  protected SpeculativeExecutor $executor;

  /**
   * The version control service.
   */
  protected VersionControlInterface $vc;

  /**
   * The ledger.
   */
  protected BranchLedger $ledger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->installSchema('dolt', ['branch_ledger']);
    $this->connection->schema()->createTable('dolt_test_item', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'label' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $this->connection->insert('dolt_test_item')->fields(['id' => 1, 'label' => 'one'])->execute();
    $this->vc = $this->container->get('dolt.version_control');
    $this->executor = $this->container->get('dolt.speculative_executor');
    $this->ledger = $this->container->get('dolt.branch_ledger');
    $this->vc->commit('Test baseline');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // setUp() skips early on other drivers, before $vc is set.
    if (isset($this->vc)) {
      foreach (array_keys($this->vc->branches()) as $branch) {
        if (preg_match('/^(trace|session)-/', $branch)) {
          $this->vc->deleteBranch($branch);
        }
      }
    }
    parent::tearDown();
  }

  /**
   * Reads the test item label on main.
   */
  protected function mainLabel(): string {
    return (string) $this->connection->query('SELECT [label] FROM {dolt_test_item} WHERE [id] = 1')->fetchField();
  }

  /**
   * Tests a write tool run on a branch, then approved: merged exactly once.
   */
  public function testRunAndApprove(): void {
    $context = ExecutionContext::fromTraceparent('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01');
    $this->assertSame('trace-4bf92f3577b34da6a3ce929d0e0e4736', $context->branch());

    $result = $this->executor->run($context, 'Rename site and item', function () {
      $this->connection->update('dolt_test_item')->fields(['label' => 'uno'])->condition('id', 1)->execute();
      $this->container->get('config.factory')->getEditable('system.site')->set('name', 'Speculative')->save();
      return 'done';
    });

    // The live site did not change; the result carries the diff.
    $this->assertSame('done', $result->result);
    $this->assertTrue($result->hasChanges());
    $this->assertSame('one', $this->mainLabel());
    $this->assertNotSame('Speculative', $this->container->get('config.factory')->get('system.site')->get('name'));
    $this->assertSame(['config', 'dolt_test_item'], $result->diff['tables']);
    $this->assertSame(['config', 'dolt_test_item'], $this->executor->diff($context->branch())['tables']);
    $this->assertSame($context->spanId, $result->toArray()['span_id']);

    $mainBefore = $this->vc->hashOf('main');
    $record = $this->executor->approve($context->branch(), 'Looks good');
    $this->assertSame('merged', $record['status']);
    $this->assertSame($context->traceId, $record['trace_id']);
    $this->assertSame('uno', $this->mainLabel());
    $this->assertSame('Speculative', $this->container->get('config.factory')->get('system.site')->get('name'));
    $this->assertArrayNotHasKey($context->branch(), $this->vc->branches());
    $this->assertNotSame($mainBefore, $this->vc->hashOf('main'));

    // Approving the same head again changes nothing (at-most-once).
    $this->assertSame($record, $this->ledger->find($context->branch(), $record['head_commit']));
    $this->assertCount(1, $this->ledger->list());
    $this->assertStringContainsString('merged ' . $context->branch() . ' (Rename site and item): changed config, dolt_test_item. Note: Looks good', $this->ledger->asContext()[0]);
  }

  /**
   * Tests that a branch already in main is not merged again.
   */
  public function testApproveIsAtMostOnce(): void {
    $context = ExecutionContext::create();
    $branch = $context->branch();
    $this->executor->run($context, 'Insert two', fn () => $this->connection->insert('dolt_test_item')->fields(['id' => 2, 'label' => 'two'])->execute());
    // An earlier approval merged the branch, then stopped before cleaning up.
    $this->vc->merge($branch, 'main', 'Interrupted approval');

    $record = $this->executor->approve($branch);
    $this->assertSame('merged', $record['status']);
    $log = $this->connection->query('SELECT [message] FROM [dolt_log]')->fetchCol();
    $this->assertContains('Interrupted approval', $log);
    $this->assertNotContains("Merge $branch", $log);
    $this->assertSame(2, (int) $this->connection->query('SELECT COUNT(*) FROM {dolt_test_item}')->fetchField());
  }

  /**
   * Tests that a rejected branch is dropped and recorded.
   */
  public function testReject(): void {
    $context = ExecutionContext::create();
    $this->executor->run($context, 'Bad change', function () {
      $this->connection->delete('dolt_test_item')->execute();
    });
    $record = $this->executor->reject($context->branch(), 'Deletes everything');
    $this->assertSame('rejected', $record['status']);
    $this->assertSame('one', $this->mainLabel());
    $this->assertArrayNotHasKey($context->branch(), $this->vc->branches());
    $this->assertStringContainsString('rejected ' . $context->branch(), $this->ledger->asContext()[0]);
  }

  /**
   * Tests step commits, reading AS OF a step and re-running from a step.
   */
  public function testReplay(): void {
    $first = ExecutionContext::create();
    $second = $first->child();
    $this->assertSame($first->branch(), $second->branch());
    $this->executor->run($first, 'Step one', fn () => $this->connection->update('dolt_test_item')->fields(['label' => 'step one'])->execute());
    $this->executor->run($second, 'Step two', fn () => $this->connection->update('dolt_test_item')->fields(['label' => 'step two'])->execute());

    $steps = $this->executor->steps($first->branch());
    $this->assertSame([$first->spanId, $second->spanId], array_keys($steps));
    $this->assertSame('step one', $this->executor->readAsOf($steps[$first->spanId], 'dolt_test_item', ['id' => 1])[0]['label']);
    $this->assertSame('step two', $this->executor->readAsOf($steps[$second->spanId], 'dolt_test_item', ['id' => 1])[0]['label']);

    // Re-run step two on a new branch, differently.
    $replay = $this->executor->replayFrom($first->branch(), $second->spanId);
    $this->assertNotSame($first->branch(), $replay->branch());
    $this->assertSame('step one', $this->executor->readAsOf($replay->branch(), 'dolt_test_item', ['id' => 1])[0]['label']);
    $this->executor->run($replay, 'Step two, again', fn () => $this->connection->update('dolt_test_item')->fields(['label' => 'step two b'])->execute());
    $this->assertSame('step two b', $this->executor->readAsOf($replay->branch(), 'dolt_test_item', ['id' => 1])[0]['label']);
    $this->assertSame('step two', $this->executor->readAsOf($first->branch(), 'dolt_test_item', ['id' => 1])[0]['label']);
    $this->assertSame('one', $this->mainLabel());
  }

  /**
   * Tests that every call in a session shares one branch.
   */
  public function testSessionBranch(): void {
    $a = ExecutionContext::forSession('mcp-session-1');
    $b = ExecutionContext::forSession('mcp-session-1', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01');
    $this->assertSame($a->branch(), $b->branch());
    $this->assertNotSame($a->branch(), ExecutionContext::forSession('mcp-session-2')->branch());
    $this->executor->run($a, 'Call one', fn () => $this->connection->insert('dolt_test_item')->fields(['id' => 2, 'label' => 'two'])->execute());
    $this->executor->run($b, 'Call two', fn () => $this->connection->insert('dolt_test_item')->fields(['id' => 3, 'label' => 'three'])->execute());
    $this->assertCount(2, $this->executor->steps($a->branch()));
    $this->assertCount(3, $this->executor->readAsOf($a->branch(), 'dolt_test_item'));
    $this->assertCount(1, $this->executor->readAsOf('main', 'dolt_test_item'));
  }

  /**
   * Tests that the context refuses malformed trace ids.
   */
  public function testInvalidTraceparent(): void {
    $this->expectException(\InvalidArgumentException::class);
    ExecutionContext::fromTraceparent("00-'; DROP TABLE x; --");
  }

}
