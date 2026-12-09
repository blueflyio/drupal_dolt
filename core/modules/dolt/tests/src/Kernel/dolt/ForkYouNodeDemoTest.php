<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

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
 * The node lives in the test's prefixed tables and is removed with them.
 *
 * If the DOLT_STAGE_DEMO_TRANSCRIPT environment variable names a file, each
 * step is appended to it so a run can be replayed as the fallback recording.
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
    // Skipped on other drivers before the connection is set: nothing to undo.
    if (!isset($this->connection)) {
      parent::tearDown();
      return;
    }
    // Return the session to main and drop the demo branches, also when the
    // test failed.
    try {
      $this->connection->query("CALL DOLT_CHECKOUT('main')");
    }
    catch (\Exception) {
      // Already on main.
    }
    foreach ($this->branches as $branch) {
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
   */
  protected function commit(string $message): string {
    $this->connection->query("CALL DOLT_ADD('-A')");
    $this->connection->query("CALL DOLT_COMMIT('--allow-empty', '-m', :message)", [':message' => $message]);
    $hash = (string) $this->connection->query("SELECT HASHOF('HEAD')")->fetchField();
    $this->step("  commit $hash  $message");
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
   * Creates a branch from the current branch.
   */
  protected function branch(string $suffix): string {
    $branch = 'fork-you-node-' . substr($this->databasePrefix, 4) . '-' . $suffix;
    $this->branches[] = $branch;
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
    $this->step('# Stage demo rehearsal on disposable Drupal content');
    $node = Node::create(['type' => 'page', 'title' => 'Hello DrupalCon']);
    $node->save();
    $nid = (int) $node->id();
    $this->step("Created page node $nid: \"Hello DrupalCon\"");
    $this->commit('Demo baseline: page created');

    // An agent edits the page on its own branch; main is untouched.
    $agent = $this->branch('agent');
    $this->checkout($agent);
    $page = $this->page($nid);
    $page->setTitle('Fork You')->save();
    $this->step('Edited the page on the branch: "Fork You"');
    $this->commit('Agent edits the page');
    $this->assertSame('Fork You', $this->page($nid)->label());
    $this->checkout('main');
    $this->assertSame('Hello DrupalCon', $this->page($nid)->label());
    $this->step('main still reads: "' . $this->page($nid)->label() . '"');

    // One diff shows exactly the reviewed change to the page.
    $table = $this->connection->getPrefix() . 'node_field_data';
    $diff = $this->connection->query("SELECT [diff_type], [to_nid], [from_title], [to_title] FROM DOLT_DIFF('main', :branch, :table) WHERE [to_nid] = :nid", [
      ':branch' => $agent,
      ':table' => $table,
      ':nid' => $nid,
    ])->fetchAll(FetchAs::Associative);
    $this->step("> SELECT diff_type, to_nid, from_title, to_title FROM DOLT_DIFF('main', '$agent', 'node_field_data')");
    foreach ($diff as $row) {
      $this->step('  ' . implode(' | ', $row));
    }
    $this->assertSame([[
      'diff_type' => 'modified',
      'to_nid' => (string) $nid,
      'from_title' => 'Hello DrupalCon',
      'to_title' => 'Fork You',
    ]], array_map(fn ($row) => array_map('strval', $row), $diff));

    // Merge it into main.
    $this->connection->query("CALL DOLT_MERGE(:branch, '--no-ff', '-m', 'Merge the agent edit')", [':branch' => $agent]);
    $this->step("> CALL DOLT_MERGE('$agent', '--no-ff')");
    $this->assertSame('Fork You', $this->page($nid)->label());
    $this->step('main now reads: "' . $this->page($nid)->label() . '"');

    // A second edit is discarded by deleting its branch: main keeps its value.
    $discard = $this->branch('discard');
    $this->checkout($discard);
    $this->page($nid)->setTitle('Thrown away')->save();
    $this->step('Edited the page on the branch: "Thrown away"');
    $this->commit('Edit that will be discarded');
    $this->checkout('main');
    $this->connection->query("CALL DOLT_BRANCH('-D', :branch)", [':branch' => $discard]);
    $this->step("> CALL DOLT_BRANCH('-D', '$discard')");
    $this->assertSame('Fork You', $this->page($nid)->label());
    $this->step('main still reads: "' . $this->page($nid)->label() . '" (discard proven)');
  }

}
