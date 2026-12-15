<?php

declare(strict_types=1);

namespace Drupal\dolt\Hook;

use Drupal\Core\Database\Database;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mysql\RequirementsTrait;

/**
 * Hook implementations for dolt.
 */
class DoltHooks {

  use RequirementsTrait;
  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help($route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'help.page.dolt') {
      $output = '<h3>' . $this->t('About') . '</h3>';
      $output .= '<p>' . $this->t('The Dolt module provides the connection between Drupal and a <a href=":dolt">Dolt</a> database, a MySQL-compatible database with branches, commits, diffs and merges. It extends the MySQL driver.', [':dolt' => 'https://docs.dolthub.com']) . '</p>';
      return $output;
    }
    return NULL;
  }

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    if (!Database::isActiveConnection()) {
      return [];
    }
    $connection = Database::getConnection();
    if (!($connection->driver() === 'dolt' && $connection->getProvider() === 'dolt')) {
      return [];
    }
    return $this->getRuntimeRequirements($connection);
  }

}
