<?php

declare(strict_types=1);

namespace Drupal\dolt\Driver\Database\dolt\Install;

use Drupal\mysql\Driver\Database\mysql\Install\Tasks as MysqlTasks;

/**
 * Specifies installation tasks for Dolt.
 */
class Tasks extends MysqlTasks {

  /**
   * {@inheritdoc}
   */
  public function name() {
    return $this->t('Dolt (Experimental)');
  }

}
