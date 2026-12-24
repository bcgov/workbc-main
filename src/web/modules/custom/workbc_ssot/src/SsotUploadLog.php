<?php

namespace Drupal\workbc_ssot;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Shared validation-log presentation.
 */
class SsotUploadLog {

  public const ROWS_PER_PAGE = 50;

  /**
   * Determines whether an attempt is eligible for resubmission.
   */
  public static function canResubmit(?string $valid, bool $submitted): bool {
    return in_array($valid, ['success', 'overridden', 'failure'], TRUE) || ($valid === NULL && $submitted);
  }

  /**
   * Builds the validation list used by upload and log detail pages.
   */
  public static function validationDetails(array $snapshot, ?int $log_id = NULL): array {
    $build = [
      '#type' => 'container',
      '#attached' => ['library' => ['workbc_ssot/extra.admin', 'workbc_ssot/validation_results']],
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
      $total = $snapshot['validation_counts'][$endpoint] ?? count($results);
      if (!empty($snapshot['successes_summarized'])) {
        $success_count = max(0, $total - $counts_by_status['error'] - $counts_by_status['warning']);
        if ($success_count) {
          $groups['success'][] = [
            '#markup' => new TranslatableMarkup('@count validation checks passed.', ['@count' => number_format($success_count)]),
          ];
        }
      }
      if ($log_id !== NULL && isset($snapshot['table_rows'][$endpoint])) {
        foreach (self::rowGroups($snapshot, $endpoint) as $status => $numbers) {
          if ($numbers) {
            $groups[$status] = self::rowPage($snapshot, $endpoint, $status, 0, $log_id);
          }
        }
      }
      elseif (isset($snapshot['table_rows'][$endpoint])) {
        $table = $snapshot['table_rows'][$endpoint];
        $rows = [];
        if (empty($snapshot['successes_summarized'])) {
          for ($i = 0; $i < $table['count']; $i++) {
            $rows[$table['first_row'] + $i] = [];
          }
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
        '@total' => number_format($total),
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
          if (isset($snapshot['table_rows'][$endpoint]) && !($status === 'success' && !empty($snapshot['successes_summarized']))) {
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

  /**
   * Groups spreadsheet row numbers by their worst validation outcome.
   */
  public static function rowGroups(array $snapshot, string $dataset): array {
    $table = $snapshot['table_rows'][$dataset];
    $statuses = [];
    if (empty($snapshot['successes_summarized'])) {
      for ($i = 0; $i < $table['count']; $i++) {
        $statuses[$table['first_row'] + $i] = 'success';
      }
    }
    foreach ($snapshot['datasets'][$dataset] as $result) {
      if (($result['scope'] ?? NULL) === 'aggregate' || !isset($result['row'])) {
        continue;
      }
      $row = $result['row'];
      if ($result['result'] === 'error' || ($result['result'] === 'warning' && ($statuses[$row] ?? NULL) !== 'error')) {
        $statuses[$row] = $result['result'];
      }
    }
    $groups = ['error' => [], 'warning' => [], 'success' => []];
    foreach ($statuses as $row => $status) {
      $groups[$status][] = $row;
    }
    return $groups;
  }

  /**
   * Builds a bounded page of row summaries without their validation messages.
   */
  public static function rowPage(array $snapshot, string $dataset, string $status, int $page, int $log_id): array {
    $numbers = self::rowGroups($snapshot, $dataset)[$status];
    $total = count($numbers);
    $offset = $page * self::ROWS_PER_PAGE;
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ssot-validation-row-page'], 'aria-live' => 'polite'],
      'count' => ['#markup' => new TranslatableMarkup('Rows @start-@end of @total', [
        '@start' => $total ? $offset + 1 : 0,
        '@end' => min($offset + self::ROWS_PER_PAGE, $total),
        '@total' => $total,
      ])],
    ];
    $icons = ['error' => '❌', 'warning' => '⚠️', 'success' => '✅'];
    foreach (array_slice($numbers, $offset, self::ROWS_PER_PAGE) as $row) {
      $build['rows'][$row] = [
        '#type' => 'details',
        '#title' => new TranslatableMarkup('@icon Row @row', ['@icon' => $icons[$status], '@row' => $row]),
        '#attributes' => ['class' => ['ssot-validation-results-row'], 'data-validation-row' => TRUE],
        'results' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['ssot-validation-row-content']],
          'load' => [
            '#type' => 'link',
            '#title' => new TranslatableMarkup('Show validations'),
            '#url' => Url::fromRoute('workbc_ssot.validation_row', ['oid' => $log_id, 'dataset' => $dataset, 'row' => $row]),
            '#attributes' => ['class' => ['ssot-validation-load-row']],
          ],
        ],
      ];
    }
    foreach (['previous' => $page - 1, 'next' => $page + 1] as $direction => $target) {
      if ($target >= 0 && $target * self::ROWS_PER_PAGE < $total) {
        $build['pager'][$direction] = [
          '#type' => 'link',
          '#title' => $direction === 'previous' ? new TranslatableMarkup('Previous rows') : new TranslatableMarkup('Next rows'),
          '#url' => Url::fromRoute('workbc_ssot.validation_rows', ['oid' => $log_id, 'dataset' => $dataset, 'status' => $status, 'page' => $target]),
          '#attributes' => ['class' => ['ssot-validation-page-link'], 'data-validation-direction' => $direction],
          '#prefix' => ' ',
        ];
      }
    }
    return $build;
  }

  /**
   * Builds the recorded checks for one spreadsheet row.
   */
  public static function rowDetails(array $snapshot, string $dataset, int $row): array {
    $items = [];
    foreach ($snapshot['datasets'][$dataset] as $result) {
      if (($result['scope'] ?? NULL) !== 'aggregate' && ($result['row'] ?? NULL) === $row) {
        $items[] = ['#markup' => $result['message']];
      }
    }
    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#empty' => new TranslatableMarkup('No validations were applied to this row.'),
    ];
  }

}
