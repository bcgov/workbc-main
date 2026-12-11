<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\workbc_ssot\SsotUploadLog;
use PHPUnit\Framework\Attributes\Group;

#[Group('workbc_ssot')]
class SsotUploadLogTest extends SsotUploadTestBase {

  public function testTableRowsAreGroupedByWorstResult(): void {
    $snapshot = [
      'datasets' => ['example' => [
        ['row' => 3, 'result' => 'success', 'message' => 'Passed'],
        ['row' => 4, 'result' => 'success', 'message' => 'Also passed'],
        ['row' => 4, 'result' => 'warning', 'message' => 'Warning'],
        ['row' => 5, 'result' => 'warning', 'message' => 'Another warning'],
        ['row' => 5, 'result' => 'error', 'message' => 'Error'],
      ]],
      'table_rows' => ['example' => ['first_row' => 3, 'count' => 4]],
      'validation_counts' => ['example' => 5],
    ];
    $dataset = SsotUploadLog::validationDetails($snapshot)['datasets']['example'];

    $this->assertSame('example: 1 errors, 2 warnings out of 5 validations', (string) $dataset['#title']);
    $this->assertSame('✅ Row 3', (string) $dataset['success']['rows'][0]['#title']);
    $this->assertSame('✅ Row 6', (string) $dataset['success']['rows'][1]['#title']);
    $this->assertSame('⚠️ Row 4', (string) $dataset['warning']['rows'][0]['#title']);
    $this->assertSame('❌ Row 5', (string) $dataset['error']['rows'][0]['#title']);
    $this->assertSame('details', $dataset['error']['rows'][0]['#type']);
    $this->assertSame(['Another warning', 'Error'], array_column($dataset['error']['rows'][0]['results']['#items'], '#markup'));
    $this->assertSame('No validations were applied to this row.', (string) $dataset['success']['rows'][1]['results']['#empty']);
  }

  public function testOlderSnapshotsRetainFlatResults(): void {
    $dataset = SsotUploadLog::validationDetails([
      'datasets' => ['example' => [
        ['result' => 'warning', 'message' => 'Old warning'],
        ['result' => 'success', 'message' => 'Old success'],
      ]],
    ])['datasets']['example'];

    $this->assertSame('example: 0 errors, 1 warnings out of 2 recorded results', (string) $dataset['#title']);
    $this->assertSame('Old warning', $dataset['warning']['results']['#items'][0]['#markup']);
    $this->assertSame('Old success', $dataset['success']['results']['#items'][0]['#markup']);
  }

  public function testRecordAggregateResultsAreSeparate(): void {
    $dataset = SsotUploadLog::validationDetails([
      'datasets' => ['example' => [
        ['result' => 'warning', 'message' => 'Row warning'],
        ['result' => 'success', 'message' => 'Aggregate success', 'scope' => 'aggregate'],
        ['result' => 'warning', 'message' => 'Aggregate warning', 'scope' => 'aggregate'],
        ['result' => 'error', 'message' => 'Aggregate error', 'scope' => 'aggregate'],
      ]],
    ])['datasets']['example'];

    $this->assertSame('Row warning', $dataset['warning']['results']['#items'][0]['#markup']);
    foreach (['error', 'warning', 'success'] as $status) {
      $aggregate = $dataset[$status]['aggregate'];
      $this->assertSame('details', $aggregate['#type']);
      $this->assertSame('Aggregate validation', (string) $aggregate['#title']);
      $this->assertSame('Aggregate ' . $status, $aggregate['results']['#items'][0]['#markup']);
    }
    $this->assertSame('aggregate', array_values(array_filter(array_keys($dataset['warning']), static fn($key) => $key[0] !== '#'))[0]);
  }

  public function testSuccessfulAggregateSectionStartsClosed(): void {
    $dataset = SsotUploadLog::validationDetails([
      'datasets' => ['example' => [
        ['result' => 'success', 'message' => 'Passed', 'scope' => 'aggregate'],
      ]],
    ])['datasets']['example'];

    $this->assertFalse($dataset['success']['aggregate']['#open']);
  }

}
