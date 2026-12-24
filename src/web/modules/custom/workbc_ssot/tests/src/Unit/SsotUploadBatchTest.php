<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\Core\Form\FormState;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TempStore\PrivateTempStore;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\workbc_ssot\SsotUploadBatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('workbc_ssot')]
class SsotUploadBatchTest extends SsotUploadTestBase {

  #[DataProvider('batchProvider')]
  public function testChunkedValidationMatchesDirectValidation(bool $ignore_errors, string $failure, int $rows = 251): void {
    BatchTestForm::$rowCount = $rows;
    $values = ['year' => 2026, 'source_file' => [1], 'timestamp' => new \DateTimeImmutable('2026-01-01'), 'notes' => '', 'warn_only' => $ignore_errors];
    $snapshot = ['version' => 1, 'datasets' => [], 'errors' => [], 'validation_counts' => []];
    $state = new FormState();
    $state->setValues($values);
    $state->set('validation_snapshot', $snapshot);
    $form = new BatchTestForm();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    \Drupal::getContainer()->set('logger.factory', $logger);
    $form->direct($state);
    $expected = $state->get('validation_snapshot');
    BatchTestForm::$nocLoads = 0;
    BatchTestForm::$aggregateCalls = 0;
    BatchTestForm::$interrupt = $failure === 'validator';
    $data = ['test-key' => [
      'class' => BatchTestForm::class, 'values' => $values,
      'storage' => ['validation_snapshot' => $snapshot, 'log_id' => 123],
      'stage' => 'prepare', 'datasets' => [], 'errors' => [], 'dataset_index' => 0,
      'chunk' => 0, 'processed' => 0, 'total' => 0, 'references' => [],
    ]];
    $store = $this->createMock(PrivateTempStore::class);
    $store->method('get')->willReturnCallback(static function ($key) use (&$data) {
      return $data[$key] ?? NULL;
    });
    $store->method('set')->willReturnCallback(static function ($key, $value) use (&$data): void {
      $data[$key] = $value;
    });
    $store->method('delete')->willReturnCallback(static function ($key) use (&$data): bool {
      unset($data[$key]);
      return TRUE;
    });
    $factory = $this->createMock(PrivateTempStoreFactory::class);
    $factory->method('get')->with('workbc_ssot_validation')->willReturn($store);
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $container = \Drupal::getContainer();
    $container->set('tempstore.private', $factory);
    $container->set('current_user', $account);
    $container->set('logger.factory', $logger);
    $container->set('messenger', $this->createMock(MessengerInterface::class));
    $container->set('cache_contexts_manager', new CacheContextsManager($container, ['user.permissions']));
    $context = [];
    $progress = 0;
    $calls = 0;
    try {
      do {
        SsotUploadBatch::process('test-key', $context);
        $this->assertGreaterThanOrEqual($progress, $context['finished']);
        $progress = $context['finished'];
        if ($calls === 1) {
          $this->assertStringContainsString("100 of $rows rows. Overall: 100 of " . ($rows + 1) . ' rows.', (string) $context['message']);
        }
        if (empty($data['test-key']['completed'])) {
          $this->assertLessThan(8192, strlen(serialize($data['test-key'])));
          $data['test-key'] = unserialize(serialize($data['test-key']));
        }
        $calls++;
        if ($calls === 2 && $failure === 'missing-input') {
          unset($data['test-key:example:rows:1']);
        }
        if ($calls === 2 && $failure === 'missing-results') {
          unset($data['test-key:example:results:0']);
        }
        $this->assertLessThan((int) ceil($rows / 100) + 9, $calls);
      } while ($progress < 1);
      $completed = SsotUploadBatch::completed('test-key', BatchTestForm::class);
      $this->assertSame(1, BatchTestForm::$nocLoads);
      if ($failure !== '') {
        $this->assertFalse($completed['confirmation']);
        $this->assertNotEmpty($completed['validation_snapshot']['errors']);
        $this->assertSame($failure === 'missing-results' ? 0 : 100, $completed['validation_snapshot']['table_rows']['example']['count']);
        $this->assertSame($failure === 'missing-results' ? 0 : 600, $completed['validation_snapshot']['validation_counts']['example']);
        $this->assertNull($completed['datasets']);
        $this->assertArrayNotHasKey('datasets', $data['test-key']);
      }
      else {
        $this->assertSame($expected, $completed['validation_snapshot']);
        $this->assertTrue($completed['confirmation']);
        $this->assertSame(!$ignore_errors, (bool) ($completed['rule_errors'] ?? FALSE));
        $this->assertSame(3, BatchTestForm::$aggregateCalls);
        $this->assertSame((int) ceil($rows / 100) + 7, $calls);
        $this->assertSame(6 * $rows + 1, $completed['validation_snapshot']['validation_counts']['example']);
        $this->assertTrue($completed['validation_snapshot']['successes_summarized']);
        if (!empty($completed['rule_errors'])) {
          $this->assertArrayNotHasKey('datasets', $data['test-key']);
        }
        else {
          $this->assertSame(['example', 'record', 'empty'], array_keys($data['test-key']['datasets']));
          $this->assertArrayNotHasKey('rows', $data['test-key']['datasets']['example']['metadata']);
          $this->assertArrayHasKey('test-key:example:rows:0', $data);
          $this->assertArrayNotHasKey('test-key:example:results:0', $data);
          $restored = SsotUploadBatch::restoreDatasets('test-key', BatchTestForm::class);
          $this->assertCount($rows, $restored['example']['rows']);
          $this->assertCount(1, $restored['record']['rows']);
          $this->assertSame([], $restored['empty']['rows']);
        }
      }
      $this->assertNull(SsotUploadBatch::completed('test-key', TestGenericForm::class));
      SsotUploadBatch::process('test-key', $context);
      $this->assertSame(1, $context['finished']);
      $this->assertSame($completed, SsotUploadBatch::completed('test-key', BatchTestForm::class));
      SsotUploadBatch::delete('test-key');
      $this->assertSame([], $data);
    }
    finally {
      BatchTestForm::$interrupt = FALSE;
      BatchTestForm::$rowCount = 251;
      $state->clearErrors();
    }
  }

  public static function batchProvider(): array {
    return [
      'errors across chunk boundaries' => [FALSE, ''],
      'global override across chunks' => [TRUE, ''],
      'interrupted validation retains only completed rows' => [FALSE, 'validator'],
      'missing input chunk retains completed rows' => [FALSE, 'missing-input'],
      'expired results prevent confirmation' => [FALSE, 'missing-results'],
      'skills-sized table with 105840 row validations' => [FALSE, '', 17640],
    ];
  }

}

class BatchTestForm extends TestGenericForm {

  public static int $nocLoads = 0;
  public static int $aggregateCalls = 0;
  public static bool $interrupt = FALSE;
  public static int $rowCount = 251;

  public function __construct() {
    parent::__construct([
      'example' => [
        'sheet' => 'Data', 'shape' => 'table', 'range' => 'A3:F' . (self::$rowCount + 2),
        'fields' => [
          'noc' => ['type' => 'noc'],
          'num' => ['type' => 'pct', 'aggregate_validators' => ['aggregateCount' => ['callback' => 'aggregateCount', 'options' => ['count' => self::$rowCount]]]],
          'score1' => ['type' => 'pct'],
          'score2' => ['type' => 'pct'],
          'score3' => ['type' => 'pct'],
          'score4' => ['type' => 'pct'],
        ],
      ],
      'record' => ['sheet' => 'Summary', 'shape' => 'record', 'fields' => ['num' => ['cell' => 'B3', 'type' => 'num']]],
      'empty' => ['sheet' => 'Empty', 'shape' => 'table', 'range' => 'A6:A6', 'fields' => ['num' => ['type' => 'num']]],
    ]);
  }

  protected function loadNocs(): array {
    self::$nocLoads++;
    return parent::loadNocs();
  }

  public function prepareValidation(FormStateInterface $form_state): void {
    $rows = [];
    for ($i = 0; $i < self::$rowCount; $i++) {
      $rows[] = ['noc' => SsotUploadTestBase::nocs()[0], 'num' => $i === 100 || $i === 250 ? -1 : 5, 'score1' => 5, 'score2' => 5, 'score3' => 5, 'score4' => 5];
    }
    $form_state->set('datasets', [
      'example' => ['rows' => $rows, 'first_row' => 3, 'range' => $this->toc['example']['range']],
      'record' => ['rows' => [['num' => 5]]],
      'empty' => ['rows' => [], 'first_row' => 6],
    ]);
    $form_state->set('crosschecks', []);
  }

  public function validateDatasetRows(string $endpoint, array $dataset, ?array $crosscheck, bool $ignore_errors): array {
    if (self::$interrupt && ($dataset['first_row'] ?? 0) === 103) {
      throw new \RuntimeException('Interrupted row validation.');
    }
    return parent::validateDatasetRows($endpoint, $dataset, $crosscheck, $ignore_errors);
  }

  public function validateDatasetAggregate(string $endpoint, array $rows, bool $ignore_errors): array {
    self::$aggregateCalls++;
    return parent::validateDatasetAggregate($endpoint, $rows, $ignore_errors);
  }

  public function recordValidationAttempt(FormStateInterface $form_state, bool $pending = FALSE): void {
    $snapshot = $form_state->get('validation_snapshot');
    $snapshot['errors'] = array_values(array_map('strval', $form_state->getErrors()));
    $form_state->set('validation_snapshot', $snapshot);
  }

  public function direct(FormStateInterface $form_state): void {
    $this->validateUpload($form_state);
    $this->recordValidationAttempt($form_state);
  }

}
