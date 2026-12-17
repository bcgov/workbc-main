<?php

namespace Drupal\workbc_ssot\Plugin\views\filter;

use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\InOperator;

/**
 * Filters validation outcomes, including historical unknown values.
 */
#[ViewsFilter('workbc_ssot_validation')]
class SsotValidationFilter extends InOperator {

  public function getValueOptions() {
    $this->valueOptions = [
      'success' => $this->t('✅ Valid'),
      'failure' => $this->t('❌ Invalid'),
      'overridden' => $this->t('⚠️ Errors overridden'),
      'unknown' => $this->t('❓ Unknown'),
    ];
    return $this->valueOptions;
  }

  protected function opSimple() {
    if (!$this->value) {
      return;
    }
    $this->ensureMyTable();
    $field = "$this->tableAlias.$this->realField";
    $values = array_values($this->value);
    $unknown = in_array('unknown', $values, TRUE);
    $values = array_values(array_diff($values, ['unknown']));
    $negate = $this->operator === 'not in';
    $condition = $this->query->getConnection()->condition($negate ? 'AND' : 'OR');
    if ($values) {
      $condition->condition($field, $values, $negate ? 'NOT IN' : 'IN');
    }
    if ($unknown) {
      $negate ? $condition->isNotNull($field) : $condition->isNull($field);
    }
    elseif ($negate) {
      $condition = $this->query->getConnection()->condition('OR')
        ->condition($condition)->isNull($field);
    }
    $this->query->addWhere($this->options['group'], $condition);
  }

}
