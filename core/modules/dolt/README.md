# Dolt database driver and version control (experimental)

The `dolt` module is a database driver for [Dolt](https://docs.dolthub.com),
a MySQL-compatible database with Git-style branches, commits, diffs and
merges. It extends the core `mysql` driver and overrides only what Dolt does
differently. It also provides `dolt.version_control`, a service for branch,
commit, diff, merge and rollback through Dolt's SQL procedures.

## Connecting

```php
$databases['default']['default'] = [
  'driver' => 'dolt',
  'namespace' => 'Drupal\\dolt\\Driver\\Database\\dolt',
  'autoload' => 'core/modules/dolt/src/Driver/Database/dolt/',
  'dependencies' => [
    'mysql' => [
      'namespace' => 'Drupal\\mysql',
      'autoload' => 'core/modules/mysql/src/',
    ],
  ],
  'database' => 'drupal',
  'host' => '127.0.0.1',
  'port' => 3306,
  'username' => 'drupal',
  'password' => '',
  'isolation_level' => 'READ COMMITTED',
];
```

As a URL, for example for `SIMPLETEST_DB`:
`dolt://user:pass@127.0.0.1:3306/drupal?module=dolt`.

A connection can be bound to a branch with the `branch` option. It then opens
the branch-qualified database `drupal/<branch>`, so every query on that
connection reads and writes the branch and no other connection is affected.

## Version control service

`dolt.version_control` (`VersionControlInterface`):

| Method | Dolt SQL |
| --- | --- |
| `branchConnection($branch)` | connection key `<key>__dolt__<branch>` on `<db>/<branch>` |
| `createBranch()`, `deleteBranch()`, `branches()` | `DOLT_BRANCH()`, `dolt_branches` |
| `commit()` | `DOLT_ADD('-A')`, `DOLT_COMMIT()` |
| `diff()` | `DOLT_DIFF_SUMMARY()`, `DOLT_DIFF()` |
| `merge()` | `DOLT_MERGE('--no-ff')`, aborted on conflict |
| `rollback()` | `DOLT_RESET('--hard')` |
| `ensureIgnored()` | `dolt_ignore` |

No method calls `DOLT_CHECKOUT`: branch state never leaks into the site's
own connection or outlives a request.

Configuration (the `config` table) and content (entity tables) are in the
same database, so a commit versions both and a merge moves both. `diff()`
decodes config rows into changed keys.

### Tables that are never versioned

`cache_*`, `cachetags`, `semaphore` (lock), `queue`, `sessions` and `flood`
are added to `dolt_ignore`. They are never committed, so a merge never
carries, conflicts on, or wipes them, and a new branch starts without them
(Drupal recreates cache, lock and queue tables on demand).

The better option for a site that runs on Dolt is to keep these bins out of
SQL entirely: put cache, lock, flood, queue and sessions on Redis or Valkey
(for example with the contributed `redis` module). `dolt_ignore` then covers
anything left in SQL.

## Speculative execution

`dolt.speculative_executor` runs site writes on a throwaway branch and
returns them with their row-level diff. It is the execution-context seam a
tool runner (for example the contributed Tool API's runner, or an MCP server)
calls around a write tool:

```php
$context = ExecutionContext::fromTraceparent($request->headers->get('traceparent'));
$result = $executor->run($context, 'Create event page', fn () => $tool->execute());
// $result->toArray() carries branch, trace/span ids and the diff (content
// and config) to return with the tool result.
$executor->approve($context->branch());   // merge into main
$executor->reject($context->branch());    // drop the branch
```

- The branch is `trace-<W3C trace id>`; `ExecutionContext::forSession()`
  gives every call of one MCP session the branch `session-<hash>`.
- While the work runs, the site's own connection is switched to
  `<db>/<branch>` with `USE`, so entity, config and every other storage on
  the database service write to the branch unchanged. Entity memory cache
  and config factory are reset on the way in and out; persistent cache bins
  are emptied after a merge.
- Each step is one commit whose message starts with `[span:<span id>]`.

### Replay

Every step is a Dolt commit tagged with its span id, so no separate
serializer or replay format is needed:

- `steps($branch)` lists the step commits not yet on main, by span id.
- `readAsOf($ref, $table, $conditions)` reads a table `AS OF` a step
  commit (or any ref).
- `replayFrom($branch, $spanId)` creates a new branch at the commit before
  that step and returns a context for it; running the step's work again in
  that context re-runs it from the same state.

### At-most-once for site data

`approve()` does not merge a branch head that main already contains (an
earlier approval that merged and then failed before cleaning up, or two
approvals that raced). Dolt merges are idempotent on data, so a branch's
changes reach main at most once.

Out of scope: side effects outside the database. Mail sent, HTTP calls
made, files written or queue items handed to an external worker while the
work ran on the branch are not versioned, are not undone by `reject()`, and
are not deduplicated by `approve()`. Tools with external side effects should
defer them until after approval.

## Workspaces on Dolt branches

`dolt.workspace_branches` stores a workspace as the branch `ws-<id>`:

- `executeInWorkspace($id, $work)` runs work on the branch and commits it.
  Because staging happens at the database level, every table stages,
  configuration included, not only revisionable entities.
- `diff($id)` returns everything the workspace changed since it left main.
- `publish($id)` merges into main with conflict detection: a conflict
  throws `MergeConflictException` and leaves main and the workspace as they
  were. `discard($id)` drops the branch.

The method names mirror the core Workspaces manager
(`executeInWorkspace()`), so core Workspaces can delegate storage to this
service on Dolt sites. That delegation (an alternative workspace publisher
and association storage) is not part of this change.

## Branch ledger

Every `approve()` and `reject()` (and so every workspace publish or
discard) is recorded in the `branch_ledger` table on main: branch, trace id,
base, head and merge commits, the last step's label, the reviewer's note
and which tables changed. Deciding on the same branch head twice returns
the existing record. `dolt.branch_ledger->asContext()` returns recent
decisions as plain-text lines, so an agent can be told what was merged and
what was rejected and why. An `ai_context` consumer is planned separately.

## Beads and Drupal on one Dolt server

A Beads database and the Drupal database can share one Dolt sql-server, with
the bead id used as the proposal branch name (`hq-xxxx`). One transaction
cannot commit to both: Dolt 2.8.0 refuses with "Cannot atomically commit
changes to more than one database" (and "more than one branch / database"
for `DOLT_COMMIT`), and rolls both writes back. `CrossDatabaseTransactionTest`
pins this. Coordinate the two in the application instead: merge the Drupal
branch first, then update the bead, and treat the bead update as retryable.

## Alternate backends (spike)

CI runs core's kernel `Database` group on two more version-controlled
engines, as informational legs, using core's own drivers:

- **DoltLite** (beta), the SQLite fork on prolly trees, through core's
  `sqlite` driver: `libdoltlite.so.0` is put in place of `libsqlite3.so.0`
  for `pdo_sqlite` with `LD_LIBRARY_PATH`. DoltLite opens a branch per
  connection, so it does not share the go-mysql-server transaction-status
  bug (dolthub/dolt#12003).
- **Doltgres** 1.x through core's `pgsql` driver.

The version control service in this module speaks Dolt's MySQL dialect
(`CALL DOLT_*`); DoltLite and Doltgres expose the same operations as
functions (`SELECT dolt_commit(...)`), so a port is mostly the call syntax.

## Stage demo: fork, review, merge or discard

A five-minute walk-through of branch, edit, diff and merge or discard, using
only Dolt's own procedures and system tables. It runs on disposable data and
never touches a real site's content.

Rehearse it as a test, against any Dolt server (`SIMPLETEST_DB` as above):

```
vendor/bin/phpunit -c core --filter testStageDemo core/modules/dolt/tests/src/Kernel/dolt/ForkYouStageDemoTest.php
```

The test creates a prefixed table through the Schema API, so it is removed
with the test environment. Each step below is one assertion in that test.

On stage, the same steps in the `dolt` CLI on a throwaway database (create a
new empty directory, run `dolt init` in it and delete the directory after):

1. Baseline: create `fork_you_page`, insert `Hello DrupalCon`, then
   `CALL DOLT_ADD('-A'); CALL DOLT_COMMIT('-m', 'Demo baseline');`.
2. Fork: `CALL DOLT_BRANCH('agent');`
3. Edit on the branch: `CALL DOLT_CHECKOUT('agent');`, update the title to
   `Fork You` and commit. Main still reads `Hello DrupalCon`.
4. Review one diff:
   `SELECT diff_type, from_title, to_title FROM DOLT_DIFF('main', 'agent', 'fork_you_page');`
5. Merge: `CALL DOLT_MERGE('agent', '--no-ff', '-m', 'Merge the agent edit');`
   Main now reads `Fork You`.
6. Discard: branch `discard`, edit and commit there, then
   `CALL DOLT_BRANCH('-D', 'discard');`. Main keeps `Fork You`.
7. Time travel: `SELECT title FROM fork_you_page AS OF 'HEAD~1' WHERE id = 1;`
   reads `Hello DrupalCon` from before the merge.

`tests/fixtures/stage-demo-rehearsal.txt` is a recorded rehearsal of these
steps (Dolt 2.8.0), to show if the live run cannot be done.

## Demo: an event landing page, built by an agent on a branch

A documented manual run (no scripts). It needs a site on the dolt driver
with the contributed `tool`, `mcp_server` and `canvas` modules, and the glue
that wraps write tools in `dolt.speculative_executor` (the drupaldolt lab
carries that glue until the Tool API runner has the execution-context seam).

1. Start Dolt (patched until dolthub/dolt#12003 is fixed) and install the
   site with the `dolt` driver. Put cache, lock, queue, session and flood on
   Redis, or rely on `dolt_ignore`.
2. Connect Claude to the site's MCP endpoint (`mcp_server`). The session
   gets the branch `session-<hash>` (`ExecutionContext::forSession()`).
3. Ask: "Create a draft landing page for the Drupal Dolt meetup on
   2027-01-20 with a hero, agenda and sign-up section." Claude calls the
   Canvas write tools; each call runs through `run()`, commits one step
   tagged with its span id, and returns its diff with the tool result.
4. Check that main is untouched: the live site still has no such page.
5. Review the whole session as one diff:
   `\Drupal::service('dolt.speculative_executor')->diff('session-<hash>')`
   lists the Canvas entity and field rows and any config rows.
6. Approve: `->approve('session-<hash>', 'Reviewed')`. The page appears on
   main, the branch is deleted, and `dolt.branch_ledger->asContext()` shows
   the merge. Or reject, and the ledger shows that instead.
7. Optional replay: before approving, `steps()` lists one commit per tool
   call; `readAsOf()` shows the page after any call; `replayFrom()` starts a
   new branch before a call to try it differently.

The automated equivalent of steps 3 to 6, without MCP and Canvas, is
`SpeculativeExecutorTest::testRunAndApprove()` and `::testSessionBranch()`.

## Topology

Speculative and reviewed changes need the live authoring site on a Dolt
branch, so the recommended topology is:

1. **Authoring tier on Dolt as primary.** Governed authoring is low-write,
   which is the workload Dolt handles well. Proposals, agent tool runs and
   workspaces are branches; publishing is a merge.
2. **Ephemeral bins on Redis/Valkey.** Cache, lock, session, queue and
   flood live outside SQL. `dolt_ignore` covers any that remain, so merges
   never wipe cache.
3. **Optional delivery tier on MySQL/MariaDB or a read replica**, fed by
   merges to `main`, for high-traffic anonymous delivery.

This replaces the "Option 2" topology of the June 2026 whitepaper
*Lightening Drupal CMS Core: The AMCS Control Plane*, which keeps Dolt as an
off-hot-path mirror only. A mirror cannot run a change on a branch of the
live site before it is approved.

## Corrections to the design papers

Facts in the June/August 2026 papers that are out of date:

- Beads already runs on Dolt (in Gas City), not only on JSONL plus SQLite.
- DoltLite exists (beta): an embedded, per-connection Dolt where a
  connection opens `db@branch`.
- Doltgres, the PostgreSQL-compatible sibling, is at 1.0.
- The stock Dolt transaction bug Drupal hits is
  [dolthub/dolt#12003](https://github.com/dolthub/dolt/issues/12003): after
  a DDL statement implicitly commits, Dolt keeps reporting
  `SERVER_STATUS_IN_TRANS`, so PDO refuses the next `beginTransaction()`
  with "There is already an active transaction". The fix is proposed in
  dolthub/go-mysql-server#3709.

## Known limitations

- Stock Dolt (2.8.0 and earlier) needs the go-mysql-server fix above. CI
  builds Dolt v2.8.0 with it; see `.github/workflows/dolt-database-tests.yml`.
- Dolt does not accept a storage engine clause on temporary tables; the
  driver omits it.
- External side effects of code run on a branch (mail, HTTP calls, files)
  are not versioned and are not undone by dropping a branch.
