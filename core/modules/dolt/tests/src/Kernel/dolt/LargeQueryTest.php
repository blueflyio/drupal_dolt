<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Tests\mysql\Kernel\mysql\LargeQueryTest as BaseMySqlTest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs the MySQL driver's LargeQueryTest against the Dolt driver.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class LargeQueryTest extends BaseMySqlTest {

  /**
   * Tests truncation of queries larger than max_allowed_packet.
   *
   * Dolt reports max_allowed_packet (1 GiB by default) but does not reject
   * larger packets, so the parent test would build and send a 1 GiB query
   * and then fail because no error comes back. Skipped as a known Dolt
   * difference rather than run.
   */
  public function testMaxAllowedPacketQueryTruncating(): void {
    $this->markTestSkipped('Dolt does not enforce max_allowed_packet; a query larger than it is accepted.');
  }

}
