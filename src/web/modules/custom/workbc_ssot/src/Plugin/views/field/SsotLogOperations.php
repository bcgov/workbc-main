<?php

namespace Drupal\workbc_ssot\Plugin\views\field;

use Drupal\Core\Url;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;

/**
 * Provides operations for an upload log row.
 */
#[ViewsField('workbc_ssot_log_operations')]
class SsotLogOperations extends FieldPluginBase {

  public function render(ResultRow $values) {
    $id = $this->getValue($values);
    $links = [
      'view' => ['title' => $this->t('View'), 'url' => Url::fromRoute('workbc_ssot.log_view', ['oid' => $id])],
    ];
    if ($this->getValue($values, 'submitted')) {
      $links['resubmit'] = ['title' => $this->t('Resubmit'), 'url' => Url::fromRoute('workbc_ssot.log_resubmit', ['oid' => $id])];
    }
    return ['#type' => 'operations', '#links' => $links];
  }

}
