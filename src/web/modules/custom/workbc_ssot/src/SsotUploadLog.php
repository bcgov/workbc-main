<?php

namespace Drupal\workbc_ssot;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Shared validation-log presentation.
 */
class SsotUploadLog {

  /**
   * Builds the validation list used by confirmation and log detail pages.
   */
  public static function validationDetails(array $snapshot): array {
    $build = [
      '#type' => 'details',
      '#title' => new TranslatableMarkup('Validation results'),
      '#open' => FALSE,
    ];
    foreach ($snapshot['datasets'] ?? [] as $endpoint => $results) {
      $items = [];
      foreach ($results as $result) {
        $items[] = ['#markup' => $result['message']];
      }
      if ($items) {
        $build[$endpoint] = [
          '#type' => 'details',
          '#title' => $endpoint,
          '#open' => TRUE,
          'results' => ['#theme' => 'item_list', '#items' => $items],
        ];
      }
    }
    if (!empty($snapshot['errors'])) {
      $build['errors'] = [
        '#theme' => 'item_list',
        '#title' => new TranslatableMarkup('Form errors'),
        '#items' => array_map(static fn($message) => ['#markup' => $message], $snapshot['errors']),
      ];
    }
    return $build;
  }

}
