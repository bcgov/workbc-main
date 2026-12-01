<?php

namespace Drupal\workbc_ssot\Plugin\views\field;

use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Drupal\workbc_ssot\SsotUploadForms;

/**
 * Displays the registered title for a datasheet ID.
 */
#[ViewsField('workbc_ssot_datasheet_name')]
class SsotDatasheetName extends FieldPluginBase {

  public function render(ResultRow $values) {
    $id = (string) $this->getValue($values);
    $class = SsotUploadForms::formClass($id);
    return ['#plain_text' => $class ? $this->t($class::getUploadTitle()) : $id];
  }

}
