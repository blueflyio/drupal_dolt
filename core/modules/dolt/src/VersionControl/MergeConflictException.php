<?php

declare(strict_types=1);

namespace Drupal\dolt\VersionControl;

/**
 * Thrown when a Dolt merge stops on conflicts or constraint violations.
 *
 * The merge is aborted before this is thrown, so the target branch is left
 * as it was before the merge was attempted.
 */
class MergeConflictException extends \RuntimeException {

  public function __construct(
    string $message,
    public readonly string $source,
    public readonly string $target,
    public readonly int $conflicts = 0,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, 0, $previous);
  }

}
