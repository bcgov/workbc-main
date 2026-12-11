<?php

namespace Drupal\workbc_ssot;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Shared validation-log presentation.
 */
class SsotUploadLog {

  /**
   * Determines whether an attempt is eligible for resubmission.
   */
  public static function canResubmit(?string $valid, bool $submitted): bool {
    return in_array($valid, ['success', 'overridden', 'failure'], TRUE) || ($valid === NULL && $submitted);
  }

  /**
   * Builds the validation list used by upload and log detail pages.
   */
  public static function validationDetails(array $snapshot): array {
    $build = [
      '#type' => 'container',
      '#attached' => ['library' => ['workbc_ssot/extra.admin']],
      '#attributes' => ['class' => ['ssot-validation-results']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => new TranslatableMarkup('Validation results')],
    ];
    if (!empty($snapshot['errors'])) {
      $build['form_errors'] = [
        '#type' => 'details',
        '#title' => new TranslatableMarkup('Form errors'),
        '#attributes' => ['class' => ['ssot-validation-results-form']],
        '#open' => TRUE,
        'results' => [
          '#theme' => 'item_list',
          '#items' => array_map(static fn($message) => ['#markup' => $message], $snapshot['errors']),
        ],
      ];
    }
    foreach ($snapshot['datasets'] ?? [] as $endpoint => $results) {
      $groups = ['error' => [], 'warning' => [], 'success' => []];
      $aggregate_groups = ['error' => [], 'warning' => [], 'success' => []];
      $counts_by_status = ['error' => 0, 'warning' => 0];
      foreach ($results as $result) {
        if (isset($counts_by_status[$result['result']])) {
          $counts_by_status[$result['result']]++;
        }
        if (($result['scope'] ?? null) === 'aggregate') {
          $aggregate_groups[$result['result']][] = ['#markup' => $result['message']];
        }
      }
      if (isset($snapshot['table_rows'][$endpoint])) {
        $table = $snapshot['table_rows'][$endpoint];
        $rows = [];
        for ($i = 0; $i < $table['count']; $i++) {
          $rows[$table['first_row'] + $i] = [];
        }
        foreach ($results as $result) {
          if (($result['scope'] ?? null) !== 'aggregate' && isset($result['row'])) {
            $rows[$result['row']][] = $result;
          }
        }
        $icons = ['error' => '❌', 'warning' => '⚠️', 'success' => '✅'];
        foreach ($rows as $number => $row_results) {
          $statuses = array_column($row_results, 'result');
          $status = in_array('error', $statuses, TRUE) ? 'error' : (in_array('warning', $statuses, TRUE) ? 'warning' : 'success');
          $groups[$status][] = [
            '#type' => 'details',
            '#title' => new TranslatableMarkup('@icon Row @row', ['@icon' => $icons[$status], '@row' => $number]),
            '#attributes' => ['class' => ['ssot-validation-results-row']],
            'results' => [
              '#theme' => 'item_list',
              '#items' => array_map(static fn($result) => ['#markup' => $result['message']], $row_results),
              '#empty' => new TranslatableMarkup('No validations were applied to this row.'),
            ],
          ];
        }
      }
      else {
        foreach ($results as $result) {
          if (($result['scope'] ?? null) !== 'aggregate') {
            $groups[$result['result']][] = ['#markup' => $result['message']];
          }
        }
      }
      $counts = [
        '@dataset' => $endpoint,
        '@errors' => number_format($counts_by_status['error']),
        '@warnings' => number_format($counts_by_status['warning']),
        '@total' => number_format($snapshot['validation_counts'][$endpoint] ?? count($results)),
      ];
      $title = isset($snapshot['validation_counts'][$endpoint])
        ? new TranslatableMarkup('@dataset: @errors errors, @warnings warnings out of @total validations', $counts)
        : new TranslatableMarkup('@dataset: @errors errors, @warnings warnings out of @total recorded results', $counts);
      $dataset = [
        '#type' => 'details',
        '#title' => $title,
        '#attributes' => ['class' => ['ssot-validation-results-dataset']],
        '#open' => TRUE
      ];
      foreach (['error' => 'Errors', 'warning' => 'Warnings', 'success' => 'Successes'] as $status => $label) {
        if ($groups[$status] || $aggregate_groups[$status]) {
          $dataset[$status] = [
            '#type' => 'details',
            '#title' => new TranslatableMarkup($label),
            '#attributes' => ['class' => ['ssot-validation-results-' . $status]],
            '#open' => $status !== 'success',
          ];
          if ($aggregate_groups[$status]) {
            $dataset[$status]['aggregate'] = [
              '#type' => 'details',
              '#title' => new TranslatableMarkup('Aggregate validation'),
              '#attributes' => ['class' => ['ssot-validation-results-aggregate']],
              '#open' => false,
              'results' => [
                '#theme' => 'item_list',
                '#items' => $aggregate_groups[$status],
              ],
            ];
          }
          if (isset($snapshot['table_rows'][$endpoint])) {
            $dataset[$status]['rows'] = $groups[$status];
          }
          else {
            $dataset[$status]['results'] = [
              '#theme' => 'item_list',
              '#items' => $groups[$status],
            ];
          }
        }
      }
      $build['datasets'][$endpoint] = $dataset;
    }
    return $build;
  }

}
