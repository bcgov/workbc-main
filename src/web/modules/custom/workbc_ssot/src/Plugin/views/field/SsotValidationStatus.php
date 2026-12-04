<?php

namespace Drupal\workbc_ssot\Plugin\views\field;

use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;

/**
 * Displays the validation outcome with an accessible explanation.
 */
#[ViewsField('workbc_ssot_validation_status')]
class SsotValidationStatus extends FieldPluginBase {

  public function render(ResultRow $values) {
    return self::build($this->getValue($values));
  }

  public static function build(?string $valid, bool $show_label = FALSE): array {
    switch ($valid) {
      case 'success':
        $icon = '✅';
        $label = t('Validation passed without errors.');
        break;

      case 'failure':
        $icon = '❌';
        $label = t('Validation failed.');
        break;

      case 'overridden':
        $icon = '⚠️';
        $label = t('Validation errors were overridden.');
        break;

      default:
        $icon = '❓';
        $label = t('Validation result is unavailable.');
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $show_label ? t('@icon @label', ['@icon' => $icon, '@label' => $label]) : $icon,
      '#attributes' => ['title' => $label, 'aria-label' => $label],
    ];
  }

}
