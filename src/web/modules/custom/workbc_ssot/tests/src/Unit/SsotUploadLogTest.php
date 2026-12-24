<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\workbc_ssot\SsotUploadLog;
use PHPUnit\Framework\Attributes\Group;

#[Group('workbc_ssot')]
class SsotUploadLogTest extends SsotUploadTestBase {

  public function testLargeTableOnlyBuildsOnePageOfSummaries(): void {
    $results = [];
    for ($row = 2; $row <= 17641; $row++) {
      for ($check = 0; $check < 6; $check++) {
        $results[] = ['row' => $row, 'result' => 'success', 'message' => 'Deferred validation message'];
      }
    }
    $snapshot = [
      'datasets' => ['skills' => $results],
      'table_rows' => ['skills' => ['first_row' => 2, 'count' => 17640]],
    ];
    $display = SsotUploadLog::validationDetails($snapshot, 123);
    $page = $display['datasets']['skills']['success']['rows'];
    $this->assertCount(50, $page['rows']);
    $this->assertSame('Rows 1-50 of 17640', (string) $page['count']['#markup']);
    $this->assertSame('✅ Row 2', (string) $page['rows'][2]['#title']);
    $this->assertArrayNotHasKey('#items', $page['rows'][2]['results']);
    $this->assertSame(['oid' => 123, 'dataset' => 'skills', 'row' => 2], $page['rows'][2]['results']['load']['#url']->getRouteParameters());
    $this->assertArrayNotHasKey('previous', $page['pager']);
    $last = SsotUploadLog::rowPage($snapshot, 'skills', 'success', 352, 123);
    $this->assertCount(40, $last['rows']);
    $this->assertArrayNotHasKey('next', $last['pager']);
    $this->assertSame('Rows 17601-17640 of 17640', (string) $last['count']['#markup']);
    $this->assertCount(6, SsotUploadLog::rowDetails($snapshot, 'skills', 17641)['#items']);
  }

  public function testCompactedSnapshotSummarizesSuccessAndRetainsFailureRows(): void {
    $snapshot = [
      'successes_summarized' => TRUE,
      'datasets' => ['skills' => [
        ['row' => 4, 'result' => 'warning', 'message' => 'Review this value'],
        ['row' => 7, 'result' => 'error', 'message' => 'Invalid value'],
        ['result' => 'success', 'message' => 'All NOCs are represented', 'scope' => 'aggregate'],
      ]],
      'table_rows' => ['skills' => ['first_row' => 2, 'count' => 10]],
      'validation_counts' => ['skills' => 64],
    ];

    $dataset = SsotUploadLog::validationDetails($snapshot, 123)['datasets']['skills'];

    $this->assertSame('62 validation checks passed.', (string) $dataset['success']['results']['#items'][0]['#markup']);
    $this->assertArrayNotHasKey('rows', $dataset['success']);
    $this->assertSame('⚠️ Row 4', (string) $dataset['warning']['rows']['rows'][4]['#title']);
    $this->assertSame('❌ Row 7', (string) $dataset['error']['rows']['rows'][7]['#title']);
    $this->assertSame(['error' => [7], 'warning' => [4]], array_filter(
      SsotUploadLog::rowGroups($snapshot, 'skills'),
      static fn(array $rows): bool => $rows !== []
    ));
    $this->assertSame('All NOCs are represented', $dataset['success']['aggregate']['results']['#items'][0]['#markup']);
  }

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

    $this->assertSame(['error' => [5], 'warning' => [4], 'success' => [3, 6]], SsotUploadLog::rowGroups($snapshot, 'example'));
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
