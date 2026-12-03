<?php

namespace Drupal\workbc_ssot;

use Drupal\Core\StringTranslation\TranslatableMarkup;

use function Laravel\Prompts\number;

/**
 * Shared validation-log presentation.
 */
class SsotUploadLog {

  /**
   * Determines whether an attempt is eligible for resubmission.
   */
  public static function canResubmit(?string $valid, bool $submitted): bool {
    return in_array($valid, ['success', 'overridden'], TRUE) || ($valid === NULL && $submitted);
  }

  /**
   * Builds the validation list used by upload and log detail pages.
   */
  public static function validationDetails(array $snapshot): array {
    $build = [
      '#type' => 'container',
      '#attached' => ['library' => ['workbc_ssot/validation_results']],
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
      foreach ($results as $result) {
        $groups[$result['result']][] = ['#markup' => $result['message']];
      }
      $counts = [
        '@dataset' => $endpoint,
        '@errors' => number_format(count($groups['error'])),
        '@warnings' => number_format(count($groups['warning'])),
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
        if ($groups[$status]) {
          $dataset[$status] = [
            '#type' => 'details',
            '#title' => new TranslatableMarkup($label),
            '#attributes' => ['class' => ['ssot-validation-results-' . $status]],
            '#open' => $status !== 'success',
            'results' => [
              '#theme' => 'item_list',
              '#items' => $groups[$status],
            ],
          ];
        }
      }
      $build['datasets'][$endpoint] = $dataset;
    }
    return $build;
  }

}
