<?php

namespace Drupal\workbc_ssot\Plugin\views\field;

use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\Date;
use Drupal\views\ResultRow;
use Drupal\workbc_ssot\SsotUploadForms;

/**
 * Displays yearly upload periods without a month.
 */
#[ViewsField('workbc_ssot_dataset_period')]
class SsotDatasetPeriod extends Date {

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $class = SsotUploadForms::formClass((string) $this->getValue($values, 'dataset_name'));
    $value = $this->getValue($values);
    if ($value && $class && (new $class())->getPeriodGranularity() === 'year') {
      return $this->dateFormatter->format($value, 'custom', 'Y', $this->options['timezone'] ?: NULL);
    }
    return parent::render($values);
  }

}
