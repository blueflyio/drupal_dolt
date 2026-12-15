<?php

declare(strict_types=1);

namespace Drupal\dolt\Speculative;

/**
 * The trace identity of one tool call or agent step.
 *
 * This is the execution-context seam a tool runner passes down: a W3C Trace
 * Context trace id names the throwaway branch, and the span id tags the
 * commit each step makes. The same value can carry a trace to other systems.
 *
 * @see https://www.w3.org/TR/trace-context/#traceparent-header
 */
final class ExecutionContext {

  /**
   * Constructs an ExecutionContext.
   *
   * @param string $traceId
   *   The 32 lowercase hex character W3C trace id.
   * @param string $spanId
   *   The 16 lowercase hex character W3C span (parent) id.
   * @param string|null $branch
   *   The branch to run on. Defaults to one derived from the trace id.
   */
  public function __construct(
    public readonly string $traceId,
    public readonly string $spanId,
    private readonly ?string $branch = NULL,
  ) {
    if (!preg_match('/^[0-9a-f]{32}$/', $traceId) || $traceId === str_repeat('0', 32)) {
      throw new \InvalidArgumentException('Invalid W3C trace id.');
    }
    if (!preg_match('/^[0-9a-f]{16}$/', $spanId) || $spanId === str_repeat('0', 16)) {
      throw new \InvalidArgumentException('Invalid W3C span id.');
    }
  }

  /**
   * Creates a context from a W3C traceparent header value.
   */
  public static function fromTraceparent(string $traceparent): self {
    if (!preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/', trim($traceparent), $m)) {
      throw new \InvalidArgumentException('Invalid traceparent header.');
    }
    return new self($m[1], $m[2]);
  }

  /**
   * Creates a new root context with random ids.
   */
  public static function create(): self {
    return new self(bin2hex(random_bytes(16)), bin2hex(random_bytes(8)));
  }

  /**
   * Creates a context whose branch is shared by every call in a session.
   *
   * Used for MCP sessions: every tool call in the session writes to the same
   * branch, and each call still gets its own span.
   *
   * @param string $sessionId
   *   The session id, in any format; it is hashed into the branch name.
   * @param string|null $traceparent
   *   The call's traceparent header, if the client sent one.
   */
  public static function forSession(string $sessionId, ?string $traceparent = NULL): self {
    $base = $traceparent ? self::fromTraceparent($traceparent) : self::create();
    return new self($base->traceId, $base->spanId, 'session-' . substr(hash('sha256', $sessionId), 0, 32));
  }

  /**
   * Returns a child context: same trace and branch, new span.
   */
  public function child(): self {
    return new self($this->traceId, bin2hex(random_bytes(8)), $this->branch);
  }

  /**
   * Returns the branch writes in this context go to.
   */
  public function branch(): string {
    return $this->branch ?? 'trace-' . $this->traceId;
  }

  /**
   * Returns the traceparent header value for this context.
   */
  public function traceparent(): string {
    return '00-' . $this->traceId . '-' . $this->spanId . '-01';
  }

  /**
   * Returns the tag a step commit carries in its message.
   */
  public function commitTag(): string {
    return '[span:' . $this->spanId . ']';
  }

}
