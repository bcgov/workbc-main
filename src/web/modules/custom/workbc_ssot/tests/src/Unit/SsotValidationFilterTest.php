<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\workbc_ssot\Plugin\views\filter\SsotValidationFilter;
use PHPUnit\Framework\Attributes\Group;

#[Group('workbc_ssot')]
class SsotValidationFilterTest extends UnitTestCase {

  public function testOptionsIncludeStatusIcons(): void {
    $filter = new SsotValidationFilter([], 'workbc_ssot_validation', []);
    $filter->setStringTranslation($this->getStringTranslationStub());

    $this->assertSame([
      'success' => '✅ Valid',
      'failure' => '❌ Invalid',
      'overridden' => '⚠️ Errors overridden',
      'unknown' => '❓ Unknown',
    ], array_map(static fn($label): string => (string) $label, $filter->getValueOptions()));
  }

}
