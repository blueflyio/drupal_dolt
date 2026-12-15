<?php

declare(strict_types=1);

namespace Drupal\dolt\Speculative;

/**
 * The outcome of work run on a throwaway branch, with its row-level diff.
 */
final class SpeculativeResult {

  /**
   * Constructs a SpeculativeResult.
   *
   * @param \Drupal\dolt\Speculative\ExecutionContext $context
   *   The context the work ran in.
   * @param string $branch
   *   The branch the work wrote to.
   * @param string $before
   *   The branch head before the work ran.
   * @param string $commit
   *   The step commit the work produced; equal to $before if nothing changed.
   * @param mixed $result
   *   What the work returned.
   * @param array $diff
   *   The row-level diff of this step, content and config, as returned by
   *   \Drupal\dolt\VersionControl\VersionControlInterface::diff().
   */
  public function __construct(
    public readonly ExecutionContext $context,
    public readonly string $branch,
    public readonly string $before,
    public readonly string $commit,
    public readonly mixed $result,
    public readonly array $diff,
  ) {}

  /**
   * Whether the work changed any versioned data.
   */
  public function hasChanges(): bool {
    return $this->before !== $this->commit;
  }

  /**
   * Returns a plain array, suitable to return with a tool result.
   */
  public function toArray(): array {
    return [
      'branch' => $this->branch,
      'trace_id' => $this->context->traceId,
      'span_id' => $this->context->spanId,
      'before' => $this->before,
      'commit' => $this->commit,
      'diff' => $this->diff,
    ];
  }

}
