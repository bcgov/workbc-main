<?php

namespace Drupal\workbc_ssot\Plugin\views\filter;

use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\InOperator;
use Drupal\workbc_ssot\SsotUploadForms;

/**
 * Filters the upload log by registered datasheet.
 */
#[ViewsFilter('workbc_ssot_dataset')]
class SsotDatasetFilter extends InOperator {

  public function getValueOptions() {
    if (!isset($this->valueOptions)) {
      $this->valueOptions = [];
      foreach (SsotUploadForms::definitions() as $definition) {
        $class = $definition['class'];
        $this->valueOptions[$class::getUploadId()] = $class::getUploadTitle();
      }
      asort($this->valueOptions);
    }
    return $this->valueOptions;
  }

}
