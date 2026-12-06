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
}
