<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Core\Database\Database;

/**
 * Puts the Dolt server back as it was before a test that commits to main.
 *
 * The services under test always commit and merge into main. Without this,
 * every run leaves its prefixed tables in main's history, and the tear down's
 * DROP TABLE leaves them as uncommitted deletions in main's working set.
 *
 * Before the kernel creates any table, this records main's head and the
 * branches that exist. restoreDoltMain() then deletes every branch the test
 * made and hard-resets main to the recorded head, which drops the test's
 * commits, its tables and anything else it left uncommitted on main. Call it
 * from tearDown(), which PHPUnit also runs when setUp() or the test failed.
 *
 * Like the commits it undoes, this assumes no other client writes to the
 * server's main while the test runs.
 */
trait RestoresDoltMainTrait {

  /**
   * Main's head before the test, or NULL when nothing was recorded.
   */
  protected ?string $mainHeadBefore = NULL;

  /**
   * The branches that existed before the test.
   *
   * @var string[]
   */
  protected array $branchesBefore = [];

  /**
   * {@inheritdoc}
   */
  protected function bootKernel(): void {
    // DriverSpecificKernelTestBase skips other drivers before this runs.
    $connection = Database::getConnection();
    $this->mainHeadBefore = (string) $connection->query("SELECT HASHOF('main')")->fetchField();
    $this->branchesBefore = $connection->query('SELECT [name] FROM [dolt_branches]')->fetchCol();
    parent::bootKernel();
  }

  /**
   * Deletes the test's branches and resets main to its head before the test.
   */
  protected function restoreDoltMain(): void {
    if ($this->mainHeadBefore === NULL) {
      return;
    }
    // Branch connections opened by the services would keep their branches
    // checked out.
    foreach (array_keys(Database::getAllConnectionInfo()) as $key) {
      if (str_contains($key, '__dolt__')) {
        Database::removeConnection($key);
      }
    }
    $connection = Database::getConnection();
    $connection->query("CALL DOLT_CHECKOUT('main')");
    $branches = $connection->query('SELECT [name] FROM [dolt_branches]')->fetchCol();
    foreach (array_diff($branches, $this->branchesBefore, ['main']) as $branch) {
      $connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $branch]);
    }
    $connection->query("CALL DOLT_RESET('--hard', :hash)", [':hash' => $this->mainHeadBefore]);
  }

}
