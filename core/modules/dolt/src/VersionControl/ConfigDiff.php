<?php

declare(strict_types=1);

namespace Drupal\dolt\VersionControl;

/**
 * Turns DOLT_DIFF rows of the config table into changed configuration keys.
 *
 * The config data column holds serialized PHP. It is decoded without
 * allowing objects and compared key by key, so a reviewer sees which values
 * changed rather than two blobs.
 */
final class ConfigDiff {

  /**
   * Builds a reviewable diff row from a raw DOLT_DIFF row of the config table.
   *
   * @param array $row
   *   A row from DOLT_DIFF() for the config table.
   *
   * @return array
   *   An array with keys 'table', 'diff_type', 'collection', 'name' and
   *   'changes'; 'changes' maps dotted config keys to 'from' and 'to' values.
   */
  public static function fromDiffRow(array $row): array {
    $from = self::flatten(self::decode($row['from_data'] ?? NULL));
    $to = self::flatten(self::decode($row['to_data'] ?? NULL));
    $changes = [];
    foreach (array_unique(array_merge(array_keys($from), array_keys($to))) as $key) {
      if (($from[$key] ?? NULL) !== ($to[$key] ?? NULL)) {
        $changes[$key] = ['from' => $from[$key] ?? NULL, 'to' => $to[$key] ?? NULL];
      }
    }
    return [
      'table' => 'config',
      'diff_type' => $row['diff_type'] ?? '',
      'collection' => $row['to_collection'] ?? $row['from_collection'] ?? '',
      'name' => $row['to_name'] ?? $row['from_name'] ?? '',
      'changes' => $changes,
    ];
  }

  /**
   * Decodes serialized config data, refusing objects.
   */
  private static function decode(?string $data): array {
    if ($data === NULL || $data === '') {
      return [];
    }
    $value = unserialize($data, ['allowed_classes' => FALSE]);
    return is_array($value) ? $value : [];
  }

  /**
   * Flattens nested config into dot-separated keys.
   */
  private static function flatten(array $data, string $prefix = ''): array {
    $flat = [];
    foreach ($data as $key => $value) {
      $path = $prefix === '' ? (string) $key : "$prefix.$key";
      if (is_array($value) && $value !== []) {
        $flat += self::flatten($value, $path);
      }
      else {
        $flat[$path] = $value;
      }
    }
    return $flat;
  }

}
