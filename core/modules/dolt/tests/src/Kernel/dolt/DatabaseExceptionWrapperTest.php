<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Tests\mysql\Kernel\mysql\DatabaseExceptionWrapperTest as BaseMySqlTest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs the MySQL driver's DatabaseExceptionWrapperTest against the Dolt driver.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class DatabaseExceptionWrapperTest extends BaseMySqlTest {
}
