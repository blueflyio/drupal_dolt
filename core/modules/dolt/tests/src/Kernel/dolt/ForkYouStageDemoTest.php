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
 * DOLT_COMMIT, DOLT_BRANCH, DOLT_DIFF, DOLT_MERGE, AS OF) on a disposable
 * table, so the same steps can be shown live against any Drupal site that
 * runs on Dolt.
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
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->branches as $branch) {
      Database::closeConnection('default', 'fork_you_' . $branch);
      try {
        $this->connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $branch]);
      }
      catch (\Exception) {
        // Already deleted by the test.
      }
    }
    parent::tearDown();
  }

  /**
   * Creates a branch from main and returns a connection pinned to it.
   */
  protected function fork(string $suffix): array {
    $branch = 'fork-you-' . substr($this->databasePrefix, 4) . '-' . $suffix;
    $this->branches[] = $branch;
    $this->connection->query('CALL DOLT_BRANCH(:branch)', [':branch' => $branch]);
    $options = $this->connection->getConnectionOptions();
    $options['branch'] = $branch;
    Database::addConnectionInfo('fork_you_' . $branch, 'default', $options);
    return [$branch, Database::getConnection('default', 'fork_you_' . $branch)];
  }

  /**
   * Stages and commits everything on the given connection's branch.
   */
  protected function commit(Connection $connection, string $message): string {
    $connection->query("CALL DOLT_ADD('-A')");
    $connection->query("CALL DOLT_COMMIT('--allow-empty', '-m', :message)", [':message' => $message]);
    return (string) $connection->query("SELECT HASHOF('HEAD')")->fetchField();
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
    $this->connection->schema()->createTable('fork_you_page', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'title' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $this->connection->insert('fork_you_page')->fields(['id' => 1, 'title' => 'Hello DrupalCon'])->execute();
    $baseline = $this->commit($this->connection, 'Demo baseline');

    // An agent edits the page on its own branch; main is untouched.
    [$branch, $agent] = $this->fork('agent');
    $agent->update('fork_you_page')->fields(['title' => 'Fork You'])->condition('id', 1)->execute();
    $this->commit($agent, 'Agent edits the page');
    $this->assertSame('Fork You', $this->title($agent));
    $this->assertSame('Hello DrupalCon', $this->title($this->connection));

    // One diff shows exactly the reviewed change.
    $table = $this->connection->getPrefix() . 'fork_you_page';
    $diff = $this->connection->query("SELECT [diff_type], [from_title], [to_title] FROM DOLT_DIFF('main', :branch, :table)", [':branch' => $branch, ':table' => $table])->fetchAll(FetchAs::Associative);
    $this->assertSame([['diff_type' => 'modified', 'from_title' => 'Hello DrupalCon', 'to_title' => 'Fork You']], $diff);

    // Merge it into main.
    $this->connection->query("CALL DOLT_MERGE(:branch, '--no-ff', '-m', 'Merge the agent edit')", [':branch' => $branch]);
    $this->assertSame('Fork You', $this->title($this->connection));

    // A second edit is discarded by deleting its branch: main keeps its value.
    [$discard, $other] = $this->fork('discard');
    $other->update('fork_you_page')->fields(['title' => 'Thrown away'])->condition('id', 1)->execute();
    $this->commit($other, 'Edit that will be discarded');
    Database::closeConnection('default', 'fork_you_' . $discard);
    $this->connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $discard]);
    $this->assertSame('Fork You', $this->title($this->connection));

    // AS OF reads the page as it was at the baseline commit.
    $this->assertSame('Hello DrupalCon', $this->title($this->connection, $baseline));
  }

}
