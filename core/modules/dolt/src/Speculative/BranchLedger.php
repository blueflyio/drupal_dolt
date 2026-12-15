<?php

declare(strict_types=1);

namespace Drupal\dolt\Speculative;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Records every branch that was merged or rejected, and why.
 *
 * The ledger lives on the main branch, so it is versioned with the site and
 * can be read back as context for later work, for example by an agent that
 * should not repeat a rejected change.
 */
class BranchLedger {

  /**
   * The ledger table.
   */
  const TABLE = 'branch_ledger';

  public function __construct(
    protected Connection $connection,
    protected TimeInterface $time,
  ) {}

  /**
   * Records a decision on a branch.
   *
   * @param string $branch
   *   The branch name.
   * @param string $status
   *   Either 'merged' or 'rejected'.
   * @param array $values
   *   Optional keys: trace_id, base_commit, head_commit, merge_commit, label,
   *   note, diff (a diff array, stored as a summary).
   *
   * @return array
   *   The stored record. If the same branch head was already recorded, the
   *   existing record is returned and nothing is written.
   */
  public function record(string $branch, string $status, array $values = []): array {
    if (!in_array($status, ['merged', 'rejected'], TRUE)) {
      throw new \InvalidArgumentException("Unknown ledger status '$status'.");
    }
    $head = $values['head_commit'] ?? '';
    $existing = $this->find($branch, $head);
    if ($existing) {
      return $existing;
    }
    $summary = [];
    foreach ($values['diff']['rows'] ?? [] as $row) {
      $summary[$row['table']] = ($summary[$row['table']] ?? 0) + 1;
    }
    try {
      $this->connection->insert(self::TABLE)->fields([
        'branch' => $branch,
        'status' => $status,
        'trace_id' => $values['trace_id'] ?? '',
        'base_commit' => $values['base_commit'] ?? '',
        'head_commit' => $head,
        'merge_commit' => $values['merge_commit'] ?? '',
        'label' => mb_substr($values['label'] ?? '', 0, 255),
        'note' => $values['note'] ?? '',
        'summary' => json_encode($summary),
        'created' => $this->time->getCurrentTime(),
      ])->execute();
    }
    catch (IntegrityConstraintViolationException) {
      // A concurrent decision on the same branch head won.
    }
    return $this->find($branch, $head);
  }

  /**
   * Returns the record for a branch head, if any.
   */
  public function find(string $branch, string $head = ''): ?array {
    $record = $this->connection->select(self::TABLE, 'l')
      ->fields('l')
      ->condition('branch', $branch)
      ->condition('head_commit', $head)
      ->execute()
      ->fetchAssoc();
    return $record ?: NULL;
  }

  /**
   * Returns the most recent records, newest first.
   */
  public function list(int $limit = 50): array {
    return $this->connection->select(self::TABLE, 'l')
      ->fields('l')
      ->orderBy('id', 'DESC')
      ->range(0, $limit)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Returns recent decisions as plain-text lines, for use as context.
   *
   * @return string[]
   *   One line per decision, newest first.
   */
  public function asContext(int $limit = 20): array {
    $lines = [];
    foreach ($this->list($limit) as $record) {
      $tables = array_keys(json_decode($record['summary'] ?: '[]', TRUE) ?: []);
      $lines[] = sprintf(
        '%s %s %s%s: %s%s',
        gmdate('Y-m-d\TH:i:s\Z', (int) $record['created']),
        $record['status'],
        $record['branch'],
        $record['label'] !== '' ? ' (' . $record['label'] . ')' : '',
        $tables ? 'changed ' . implode(', ', $tables) : 'no versioned changes',
        $record['note'] !== '' ? '. Note: ' . $record['note'] : '',
      );
    }
    return $lines;
  }

}
