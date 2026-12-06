<?php

declare(strict_types=1);

namespace Drupal\Tests\dolt\Kernel\dolt;

use Drupal\Tests\mysql\Kernel\mysql\SchemaTest as BaseMySqlTest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs the MySQL driver's SchemaTest against the Dolt driver.
 */
#[Group('Database')]
#[Group('dolt')]
#[RunTestsInSeparateProcesses]
class SchemaTest extends BaseMySqlTest {
}
