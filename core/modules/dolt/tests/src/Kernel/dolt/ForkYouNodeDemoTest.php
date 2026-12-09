<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Core\Database\Database;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\KernelTests\Core\Database\DriverSpecificKernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Stage demo rehearsal on disposable Drupal content.
 *
 * Creates a page through the entity API, branches the database, edits the
 * page on the branch, reads the Dolt diff, then proves both merge and
 * discard. Only Dolt's own procedures and system tables are used
 * (DOLT_ADD, DOLT_COMMIT, DOLT_BRANCH, DOLT_CHECKOUT, DOLT_DIFF, DOLT_MERGE).
 *
 * The test's prefixed tables are created on a demo base branch made from
 * main, before the kernel boots, so every commit and merge lands on the demo
 * branches and none on main. The tear down deletes the demo branches, and
 * with them the node and the test's tables.
 *
 * If the DOLT_STAGE_DEMO_TRANSCRIPT environment variable names a file, each
 * step is appended to it as plain text. CI sets it to
 * $RUNNER_TEMP/stage-demo-transcript.txt and uploads that file in the
 * junit-<db>-dolt artifact of .github/workflows/dolt-database-tests.yml, as a
 * text transcript to show if the demo cannot be run live.
 */
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class ForkYouNodeDemoTest extends DriverSpecificKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter'];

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
    $this->step('# Stage demo rehearsal on disposable Drupal content');
    $this->step("> CALL DOLT_CHECKOUT('-b', '$this->base')");
    parent::bootKernel();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node']);
    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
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
    // same process, on the same connection. Branches are server state, not
    // session state, so they outlive the process unless they are deleted
    // here, also when the test failed. Leave the demo branches first: a
    // checked out branch cannot be deleted.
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
   * Appends one step to the transcript, when one was asked for.
   */
  protected function step(string $text): void {
    $file = getenv('DOLT_STAGE_DEMO_TRANSCRIPT');
    if ($file) {
      file_put_contents($file, $text . "\n", FILE_APPEND);
    }
  }

  /**
   * Stages and commits everything on the current branch.
   *
   * Without '--allow-empty', DOLT_COMMIT fails when the save before it wrote
   * nothing.
   */
  protected function commit(string $message): string {
    $this->connection->query("CALL DOLT_ADD('-A')");
    $this->connection->query("CALL DOLT_COMMIT('-m', :message)", [':message' => $message]);
    $hash = (string) $this->connection->query("SELECT HASHOF('HEAD')")->fetchField();
    $this->step("> CALL DOLT_ADD('-A'); CALL DOLT_COMMIT('-m', '$message')");
    $this->step("  commit $hash");
    return $hash;
  }

  /**
   * Switches the session to a branch.
   */
  protected function checkout(string $branch): void {
    $this->connection->query('CALL DOLT_CHECKOUT(:branch)', [':branch' => $branch]);
    $this->step("> CALL DOLT_CHECKOUT('$branch')");
  }

  /**
   * Returns a branch name unique to this test run.
   */
  protected function branchName(string $suffix): string {
    $branch = 'fork-you-node-' . substr($this->databasePrefix, 4) . '-' . $suffix;
    $this->branches[] = $branch;
    return $branch;
  }

  /**
   * Creates a branch from the current branch.
   */
  protected function branch(string $suffix): string {
    $branch = $this->branchName($suffix);
    $this->connection->query('CALL DOLT_BRANCH(:branch)', [':branch' => $branch]);
    $this->step("> CALL DOLT_BRANCH('$branch')");
    return $branch;
  }

  /**
   * Loads the page fresh from the current branch.
   */
  protected function page(int $nid): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$nid]);
    return $storage->load($nid);
  }

  /**
   * Walks the demo on a real node: create, branch, edit, diff, merge, discard.
   */
  public function testNodeStageDemo(): void {
    $base = $this->base;
    $this->assertSame($base, (string) $this->connection->query('SELECT ACTIVE_BRANCH()')->fetchField());
    $main_head = (string) $this->connection->query("SELECT HASHOF('main')")->fetchField();

    $node = Node::create(['type' => 'page', 'title' => 'Hello DrupalCon']);
    $node->save();
    $nid = (int) $node->id();
    $this->step("Created page node $nid: \"Hello DrupalCon\"");
    $this->commit('Demo baseline: page created');

    // An agent edits the page on its own branch; the base is untouched.
    $agent = $this->branch('agent');
    $this->checkout($agent);
    $page = $this->page($nid);
    $page->setTitle('Fork You')->save();
    $this->step('Edited the page on the branch: "Fork You"');
    $this->commit('Agent edits the page');
    $this->assertSame('Fork You', $this->page($nid)->label());
    $this->checkout($base);
    $this->assertSame('Hello DrupalCon', $this->page($nid)->label());
    $this->step("$base still reads: \"" . $this->page($nid)->label() . '"');

    // One diff shows exactly the reviewed change to the page.
    $table = $this->connection->getPrefix() . 'node_field_data';
    $diff = $this->connection->query("SELECT [diff_type], [to_nid], [from_title], [to_title] FROM DOLT_DIFF(:base, :branch, :table) WHERE [to_nid] = :nid", [
      ':base' => $base,
      ':branch' => $agent,
      ':table' => $table,
      ':nid' => $nid,
    ])->fetchAll(FetchAs::Associative);
    $this->step("> SELECT diff_type, to_nid, from_title, to_title FROM DOLT_DIFF('$base', '$agent', '$table') WHERE to_nid = $nid");
    foreach ($diff as $row) {
      $this->step('  ' . implode(' | ', $row));
    }
    $expected = [
      [
        'diff_type' => 'modified',
        'to_nid' => (string) $nid,
        'from_title' => 'Hello DrupalCon',
        'to_title' => 'Fork You',
      ],
    ];
    $this->assertSame($expected, array_map(fn ($row) => array_map('strval', $row), $diff));

    // Merge it into the base, and check Dolt reports a clean merge.
    $merge = $this->connection->query("CALL DOLT_MERGE(:branch, '--no-ff', '-m', 'Merge the agent edit')", [':branch' => $agent])->fetchAll(FetchAs::Associative);
    $this->step("> CALL DOLT_MERGE('$agent', '--no-ff', '-m', 'Merge the agent edit')");
    foreach ($merge as $row) {
      $this->step('  ' . implode(' | ', $row));
    }
    $this->assertCount(1, $merge);
    $this->assertSame(['hash', 'fast_forward', 'conflicts', 'message'], array_keys($merge[0]));
    $this->assertSame('0', (string) $merge[0]['conflicts']);
    $this->assertSame('merge successful', $merge[0]['message']);
    $this->assertSame('Fork You', $this->page($nid)->label());
    $this->step("$base now reads: \"" . $this->page($nid)->label() . '"');

    // A second edit is discarded by deleting its branch: the base keeps its
    // value, and the discarded commit is not in the base's history.
    $discard = $this->branch('discard');
    $this->checkout($discard);
    $this->page($nid)->setTitle('Thrown away')->save();
    $this->step('Edited the page on the branch: "Thrown away"');
    $discarded = $this->commit('Edit that will be discarded');
    $this->assertSame('Thrown away', $this->page($nid)->label());
    $this->checkout($base);
    $this->connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $discard]);
    $this->step("> CALL DOLT_BRANCH('-D', '$discard')");
    $this->assertSame('0', (string) $this->connection->query('SELECT COUNT(*) FROM [dolt_branches] WHERE [name] = :branch', [':branch' => $discard])->fetchField());
    $this->assertSame('0', (string) $this->connection->query('SELECT COUNT(*) FROM [dolt_log] WHERE [commit_hash] = :hash', [':hash' => $discarded])->fetchField());
    $this->assertSame('Fork You', $this->page($nid)->label());
    $this->step("$base still reads: \"" . $this->page($nid)->label() . "\"; $discard is gone and commit $discarded is not in the log of $base");

    // The server's main branch never moved.
    $this->assertSame($main_head, (string) $this->connection->query("SELECT HASHOF('main')")->fetchField());
    $this->step("main is still at $main_head");
  }

}
