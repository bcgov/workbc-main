<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\workbc_ssot\Plugin\views\filter\SsotDatasetFilter;
use Drupal\workbc_ssot\SsotUploadForms;
use PHPUnit\Framework\Attributes\Group;

#[Group('workbc_ssot')]
class SsotDatasetFilterTest extends UnitTestCase {

  public function testOptionsComeFromRegisteredDatasheets(): void {
    $filter = new SsotDatasetFilter([], 'workbc_ssot_dataset', []);
    $options = $filter->getValueOptions();
    $expected = [];
    foreach (SsotUploadForms::definitions() as $definition) {
      $class = $definition['class'];
      $expected[$class::getUploadId()] = $class::getUploadTitle();
    }
    asort($expected);
    $this->assertSame($expected, $options);
    $this->assertArrayNotHasKey('labour_force_survey_industry', $options);
  }

}
