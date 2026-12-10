<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\KernelTests\Core\Database\DriverSpecificKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Scripted stage demo: fork the content, review one diff, merge or discard.
 *
 * Uses only Dolt's own SQL procedures and system tables (DOLT_ADD,
 * DOLT_COMMIT, DOLT_BRANCH, DOLT_CHECKOUT, DOLT_DIFF, DOLT_MERGE, AS OF) on a
 * disposable table, so the same steps can be shown live against any Drupal
 * site that runs on Dolt.
 *
 * The test's prefixed tables are created on a demo base branch made from
 * main, before the kernel boots, so every commit and merge lands on the demo
 * branches and none on main. The tear down deletes the demo branches, and
 * with them the test's tables.
 */
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class ForkYouStageDemoTest extends DriverSpecificKernelTestBase {

  /**
   * Branches created by the test, deleted on tear down.
   *
   * @var string[]
   */
  protected array $branches = [];

  /**
   * The demo base branch, made from main.
   */
  protected string $base;

  /**
   * {@inheritdoc}
   */
  protected function bootKernel(): void {
    // Switch the session to the demo base branch before the kernel creates
    // any table, so the test's tables are never in main's working set.
    // DriverSpecificKernelTestBase skips other drivers before this runs.
    $this->base = $this->branchName('base');
    Database::getConnection()->query("CALL DOLT_CHECKOUT('-b', :branch)", [':branch' => $this->base]);
    parent::bootKernel();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Skipped on other drivers before any branch was made: nothing to undo.
    if (!$this->branches) {
      parent::tearDown();
      return;
    }
    // The test runs in a separate process, and this tear down runs in that
    // same process, also when the test failed. Branches are server state, so
    // they outlive the process unless they are deleted here. Close the forks'
    // connections and leave the demo branches first: a checked out branch
    // cannot be deleted.
    foreach ($this->branches as $branch) {
      Database::closeConnection('default', 'fork_you_' . $branch);
    }
    $connection = Database::getConnection();
    try {
      $connection->query("CALL DOLT_CHECKOUT('main')");
    }
    catch (\Exception) {
      // Already on main.
    }
    foreach (array_reverse($this->branches) as $branch) {
      try {
        $connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $branch]);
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
    $branch = 'fork-you-' . substr($this->databasePrefix, 4) . '-' . $suffix;
    $this->branches[] = $branch;
    return $branch;
  }

  /**
   * Creates a branch from the base and returns a connection pinned to it.
   */
  protected function fork(string $suffix): array {
    $branch = $this->branchName($suffix);
    $this->connection->query('CALL DOLT_BRANCH(:branch)', [':branch' => $branch]);
    $options = $this->connection->getConnectionOptions();
    $options['branch'] = $branch;
    Database::addConnectionInfo('fork_you_' . $branch, 'default', $options);
    return [$branch, Database::getConnection('default', 'fork_you_' . $branch)];
  }

  /**
   * Stages and commits everything on the given connection's branch.
   *
   * Without '--allow-empty', DOLT_COMMIT fails when nothing changed. The new
   * head must differ from the old one and carry the message.
   */
  protected function commit(Connection $connection, string $message): string {
    $before = (string) $connection->query("SELECT HASHOF('HEAD')")->fetchField();
    $connection->query("CALL DOLT_ADD('-A')");
    $connection->query("CALL DOLT_COMMIT('-m', :message)", [':message' => $message]);
    $head = (string) $connection->query("SELECT HASHOF('HEAD')")->fetchField();
    $this->assertNotSame($before, $head);
    $this->assertSame($message, (string) $connection->query('SELECT [message] FROM [dolt_log] WHERE [commit_hash] = :hash', [':hash' => $head])->fetchField());
    return $head;
  }

  /**
   * Reads the page title on the given connection.
   */
  protected function title(Connection $connection, ?string $as_of = NULL): string {
    $table = $this->connection->getPrefix() . 'fork_you_page';
    $sql = 'SELECT [title] FROM `' . $table . '`' . ($as_of !== NULL ? ' AS OF :as_of' : '') . ' WHERE [id] = 1';
    return (string) $connection->query($sql, $as_of !== NULL ? [':as_of' => $as_of] : [])->fetchField();
  }

  /**
   * Walks the demo: branch, edit, diff, merge, discard and AS OF rollback.
   */
  public function testStageDemo(): void {
    $base = $this->base;
    $this->assertSame($base, (string) $this->connection->query('SELECT ACTIVE_BRANCH()')->fetchField());
    $main_head = (string) $this->connection->query("SELECT HASHOF('main')")->fetchField();

    $this->connection->schema()->createTable('fork_you_page', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'title' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $this->connection->insert('fork_you_page')->fields(['id' => 1, 'title' => 'Hello DrupalCon'])->execute();
    $baseline = $this->commit($this->connection, 'Demo baseline');

    // An agent edits the page on its own branch; the base is untouched.
    [$branch, $agent] = $this->fork('agent');
    $agent->update('fork_you_page')->fields(['title' => 'Fork You'])->condition('id', 1)->execute();
    $this->commit($agent, 'Agent edits the page');
    $this->assertSame('Fork You', $this->title($agent));
    $this->assertSame('Hello DrupalCon', $this->title($this->connection));

    // One diff shows exactly the reviewed change.
    $table = $this->connection->getPrefix() . 'fork_you_page';
    $diff = $this->connection->query("SELECT [diff_type], [from_title], [to_title] FROM DOLT_DIFF(:base, :branch, :table)", [
      ':base' => $base,
      ':branch' => $branch,
      ':table' => $table,
    ])->fetchAll(FetchAs::Associative);
    $this->assertSame([['diff_type' => 'modified', 'from_title' => 'Hello DrupalCon', 'to_title' => 'Fork You']], $diff);

    // Merge it into the base, and check Dolt reports a clean merge.
    $merge = $this->connection->query("CALL DOLT_MERGE(:branch, '--no-ff', '-m', 'Merge the agent edit')", [':branch' => $branch])->fetchAll(FetchAs::Associative);
    $this->assertCount(1, $merge);
    $this->assertSame(['hash', 'fast_forward', 'conflicts', 'message'], array_keys($merge[0]));
    $this->assertSame('0', (string) $merge[0]['conflicts']);
    $this->assertSame('merge successful', $merge[0]['message']);
    $this->assertSame('Fork You', $this->title($this->connection));

    // A second edit is discarded by deleting its branch: the base keeps its
    // value, and the discarded commit is not in the base's history.
    [$discard, $other] = $this->fork('discard');
    $other->update('fork_you_page')->fields(['title' => 'Thrown away'])->condition('id', 1)->execute();
    $discarded = $this->commit($other, 'Edit that will be discarded');
    $this->assertSame('Thrown away', $this->title($other));
    Database::closeConnection('default', 'fork_you_' . $discard);
    $this->connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $discard]);
    $this->assertSame('0', (string) $this->connection->query('SELECT COUNT(*) FROM [dolt_branches] WHERE [name] = :branch', [':branch' => $discard])->fetchField());
    $this->assertSame('0', (string) $this->connection->query('SELECT COUNT(*) FROM [dolt_log] WHERE [commit_hash] = :hash', [':hash' => $discarded])->fetchField());
    $this->assertSame('Fork You', $this->title($this->connection));

    // AS OF reads the page as it was at the baseline commit.
    $this->assertSame('Hello DrupalCon', $this->title($this->connection, $baseline));

    // The server's main branch never moved.
    $this->assertSame($main_head, (string) $this->connection->query("SELECT HASHOF('main')")->fetchField());
  }

}
