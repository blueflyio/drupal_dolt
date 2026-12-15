<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\dolt\VersionControl\MergeConflictException;
use Drupal\dolt\Workspace\WorkspaceBranches;
use Drupal\KernelTests\Core\Database\DriverSpecificKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests workspaces stored as Dolt branches.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class WorkspaceBranchesTest extends DriverSpecificKernelTestBase {

  use RestoresDoltMainTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'dolt'];

  /**
   * The workspace branches service.
   */
  protected WorkspaceBranches $workspaces;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->installSchema('dolt', ['branch_ledger']);
    $this->workspaces = $this->container->get('dolt.workspace_branches');
    $this->container->get('dolt.version_control')->commit('Test baseline');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Also runs when setUp() or the test failed. Nothing is recorded on other
    // drivers, which are skipped before the kernel boots.
    try {
      $this->restoreDoltMain();
    }
    finally {
      parent::tearDown();
    }
  }

  /**
   * Tests that config stages in a workspace and publishes by merge.
   */
  public function testStageAndPublish(): void {
    $id = $this->databasePrefix . 'stage';
    $config = $this->container->get('config.factory');
    $this->workspaces->executeInWorkspace($id, fn () => $config->getEditable('system.site')->set('slogan', 'Staged')->save());
    $this->assertNotSame('Staged', $config->get('system.site')->get('slogan'));
    $diff = $this->workspaces->diff($id);
    $this->assertSame(['config'], $diff['tables']);
    $this->assertSame('Staged', $diff['rows'][0]['changes']['slogan']['to']);

    $record = $this->workspaces->publish($id);
    $this->assertSame('merged', $record['status']);
    $this->assertSame('Staged', $config->get('system.site')->get('slogan'));
  }

  /**
   * Tests that a conflicting publish is refused and changes nothing.
   */
  public function testPublishConflict(): void {
    $id = $this->databasePrefix . 'conflict';
    $config = $this->container->get('config.factory');
    $this->workspaces->executeInWorkspace($id, fn () => $config->getEditable('system.site')->set('slogan', 'Workspace')->save());
    $config->getEditable('system.site')->set('slogan', 'Live')->save();
    $this->container->get('dolt.version_control')->commit('Live edit');

    $this->expectException(MergeConflictException::class);
    try {
      $this->workspaces->publish($id);
    }
    finally {
      $config->reset();
      $this->assertSame('Live', $config->get('system.site')->get('slogan'));
      $this->assertArrayHasKey($this->workspaces->branch($id), $this->container->get('dolt.version_control')->branches());
    }
  }

}
