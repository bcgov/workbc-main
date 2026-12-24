<?php

namespace Drupal\workbc_ssot;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStore;
use Drupal\Core\Url;
use Drupal\workbc_ssot\Form\SsotUploadFormBase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Runs spreadsheet validation progressively without writing to the SSoT.
 */
class SsotUploadBatch {

  public const CHUNK_SIZE = 100;

  private static function store(): PrivateTempStore {
    return \Drupal::service('tempstore.private')->get('workbc_ssot_validation');
  }

  public static function start(SsotUploadFormBase $form, FormStateInterface $form_state): void {
    $values = array_intersect_key($form_state->getValues(), array_flip(['year', 'month', 'source_file', 'timestamp', 'notes', 'warn_only']));
    $state = new FormState();
    $state->setValues($values);
    $state->set('validation_snapshot', ['version' => 1, 'datasets' => [], 'errors' => [], 'validation_counts' => []]);
    $state->set('resubmit_entry', $form_state->get('resubmit_entry'));
    $form->recordValidationAttempt($state, TRUE);
    if ($old_key = $form_state->get('validation_key')) {
      self::delete($old_key);
    }
    $key = Crypt::randomBytesBase64();
    self::store()->set($key, [
      'class' => get_class($form),
      'values' => $values,
      'storage' => $state->getStorage(),
      'stage' => 'prepare',
      'datasets' => [],
      'errors' => [],
      'dataset_index' => 0,
      'chunk' => 0,
      'processed' => 0,
      'total' => 0,
      'references' => [],
    ]);
    $batch = (new BatchBuilder())
      ->setTitle(t('Validating @title', ['@title' => $form::getUploadTitle()]))
      ->setInitMessage(t('Preparing the spreadsheet for validation.'))
      ->setProgressMessage(t('Validation progress: @percentage%.'))
      ->setErrorMessage(t('Spreadsheet validation was interrupted. No data has been written to the SSoT.'))
      ->addOperation([self::class, 'process'], [$key])
      ->setFinishCallback([self::class, 'finished']);
    batch_set($batch->toArray());
  }

  private static function state(array $job): FormState {
    $state = new FormState();
    $state->setValues($job['values']);
    $state->setStorage($job['storage']);
    return $state;
  }

  /**
   * Performs preparation, one row chunk, one aggregate check, or finalization.
   */
  public static function process(string $key, array &$context): void {
    $context['results']['key'] = $key;
    $store = self::store();
    $job = $store->get($key);
    if (!$job) {
      throw new \RuntimeException('The validation batch has expired or is no longer available.');
    }
    if (!empty($job['completed'])) {
      $context['finished'] = 1;
      return;
    }
    $form = new $job['class']();
    if (!$form->access(\Drupal::currentUser())->isAllowed() ||
        (!empty($job['storage']['resubmit_entry']) && !\Drupal::currentUser()->hasPermission('administer ssot settings'))) {
      throw new AccessDeniedHttpException();
    }
    $form->restoreValidationReferences($job['references']);
    try {
      switch ($job['stage']) {
        case 'prepare':
          SsotUploadMemory::measure('workbook_preparation', function () use ($key, &$job, $form, $store, &$context): void {
            $state = self::state($job);
            $form->prepareValidation($state);
            $job['errors'] = array_map('strval', $state->getErrors());
            $state->clearErrors();
            foreach ($state->get('datasets') ?? [] as $endpoint => $dataset) {
              $chunks = array_chunk($dataset['rows'], self::CHUNK_SIZE);
              $job['datasets'][$endpoint] = [
                'metadata' => array_diff_key($dataset, ['rows' => TRUE]),
                'count' => count($dataset['rows']),
                'chunks' => count($chunks),
                'validated' => 0,
                'applied' => 0,
                'aggregate' => [],
              ];
              foreach ($chunks as $index => $rows) {
                $store->set("$key:$endpoint:rows:$index", $rows);
              }
              $job['total'] += count($dataset['rows']);
            }
            $storage = $state->getStorage();
            unset($storage['datasets']);
            $job['storage'] = $storage;
            $job['stage'] = $job['errors'] || !$job['datasets'] ? 'finish' : 'rows';
            $context['message'] = t('Spreadsheet prepared. Validating @total rows.', ['@total' => $job['total']]);
          }, [
            'datasheet' => $form::getUploadId(),
            'attempt' => $job['storage']['log_id'] ?? NULL,
            'endpoint' => 'all',
            'rows' => static function () use (&$job): int {
              return $job['total'];
            },
          ]);
          break;

        case 'rows':
          $endpoint = array_keys($job['datasets'])[$job['dataset_index']];
          $dataset = &$job['datasets'][$endpoint];
          if (!$dataset['chunks']) {
            $job['stage'] = 'aggregate';
            unset($dataset);
            break;
          }
          $index = $job['chunk'];
          $rows = self::required("$key:$endpoint:rows:$index");
          $chunk = $dataset['metadata'] + ['rows' => $rows];
          if (isset($chunk['first_row'])) {
            $chunk['first_row'] += $index * self::CHUNK_SIZE;
          }
          $validated = $form->validateDatasetRows($endpoint, $chunk, $job['storage']['crosschecks'][$endpoint] ?? NULL, (bool) ($job['values']['warn_only'] ?? FALSE));
          $store->set("$key:$endpoint:results:$index", $validated['results']);
          $dataset['validated']++;
          $dataset['applied'] += $validated['applied'];
          $job['processed'] += count($rows);
          $job['chunk']++;
          $context['message'] = t('Validating @dataset: @current of @total rows. Overall: @processed of @all rows.', [
            '@dataset' => $endpoint, '@current' => min($job['chunk'] * self::CHUNK_SIZE, $dataset['count']),
            '@total' => $dataset['count'], '@processed' => $job['processed'], '@all' => $job['total'],
          ]);
          if ($job['chunk'] === $dataset['chunks']) {
            $job['stage'] = 'aggregate';
          }
          unset($dataset);
          break;

        case 'aggregate':
          $endpoint = array_keys($job['datasets'])[$job['dataset_index']];
          SsotUploadMemory::measure('dataset_aggregate_validation', function () use ($key, $endpoint, &$job, $form): void {
            $rows = self::rows($key, $endpoint, $job['datasets'][$endpoint]['chunks']);
            $aggregate = $form->validateDatasetAggregate($endpoint, $rows, (bool) ($job['values']['warn_only'] ?? FALSE));
            $job['datasets'][$endpoint]['aggregate'] = $aggregate;
            $job['datasets'][$endpoint]['applied'] += count($aggregate);
            $job['dataset_index']++;
            $job['chunk'] = 0;
            $job['stage'] = $job['dataset_index'] === count($job['datasets']) ? 'finish' : 'rows';
          }, [
            'datasheet' => $form::getUploadId(),
            'attempt' => $job['storage']['log_id'] ?? NULL,
            'endpoint' => $endpoint,
            'rows' => $job['datasets'][$endpoint]['count'],
          ]);
          $context['message'] = t('Dataset-wide validations completed for @dataset.', ['@dataset' => $endpoint]);
          break;

        case 'finish':
          SsotUploadMemory::measure('validation_snapshot_finalization', fn() => self::finalize($key, $job, $form), [
            'datasheet' => $form::getUploadId(),
            'attempt' => $job['storage']['log_id'] ?? NULL,
            'endpoint' => 'all',
            'rows' => $job['total'],
          ]);
          $context['finished'] = 1;
          $context['message'] = t('Validation results saved.');
          return;
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('workbc')->error('Validation batch failed for @sheet: @error', ['@sheet' => $form::getUploadId(), '@error' => $e->getMessage()]);
      if ($job['stage'] === 'finish') {
        throw $e;
      }
      $job['errors']['source_file'] = (string) t('Could not complete spreadsheet validation. @advice No SSoT data was written.', ['@advice' => $form->ssotFailureAdvice($e)]);
      $job['stage'] = 'finish';
    }
    $job['references'] = $form->validationReferences();
    $store->set($key, $job);
    // Reserve the final portion for aggregate checks and saving the snapshot.
    $context['finished'] = 0.02 + 0.93 * ($job['total'] ? $job['processed'] / $job['total'] : 0);
  }

  private static function required(string $key): array {
    $value = self::store()->get($key);
    if (!is_array($value)) {
      throw new \UnexpectedValueException('Temporary validation data is unavailable. Please upload the spreadsheet again.');
    }
    return $value;
  }

  private static function rows(string $key, string $endpoint, int $chunks): array {
    $rows = [];
    for ($index = 0; $index < $chunks; $index++) {
      array_push($rows, ...self::required("$key:$endpoint:rows:$index"));
    }
    return $rows;
  }

  private static function finalize(string $key, array $job, SsotUploadFormBase $form): void {
    $state = self::state($job);
    $datasets = [];
    foreach ($job['datasets'] as $endpoint => $dataset) {
      $results = [];
      try {
        for ($index = 0; $index < $dataset['validated']; $index++) {
          $chunk_results = self::required("$key:$endpoint:results:$index");
          array_push($results, ...$form->validationDetailsToRetain($chunk_results));
        }
        if (!$job['errors']) {
          $datasets[$endpoint] = $dataset['metadata'];
        }
      }
      catch (\UnexpectedValueException $e) {
        \Drupal::logger('workbc')->error('Could not restore validation data for @dataset: @error', ['@dataset' => $endpoint, '@error' => $e->getMessage()]);
        $job['errors']['source_file'] = (string) t('Temporary validation data is unavailable. Please upload the spreadsheet again.');
        $results = [];
        $dataset['validated'] = $dataset['applied'] = 0;
        $dataset['aggregate'] = [];
      }
      array_push($results, ...$dataset['aggregate']);
      $form->storeValidationResults($state, $endpoint, $dataset['metadata'], [
        'results' => $results, 'applied' => $dataset['applied'],
        'row_count' => min($dataset['count'], $dataset['validated'] * self::CHUNK_SIZE),
      ]);
    }
    $state->set('datasets', $job['errors'] ? NULL : $datasets);
    foreach ($job['errors'] as $name => $message) {
      $state->setErrorByName($name, $message);
    }
    $form->finishValidation($state);
    $form->recordValidationAttempt($state);
    $state->set('confirmation', !$state->getErrors());
    $state->set('validation_values', $job['values']);
    $storage = $state->getStorage();
    $can_confirm = !$state->getErrors() && !$state->get('rule_errors');
    $state->clearErrors();
    $completed = ['class' => $job['class'], 'completed' => TRUE, 'storage' => $storage];
    if ($can_confirm) {
      $completed['datasets'] = [];
      foreach ($job['datasets'] as $endpoint => $dataset) {
        $completed['datasets'][$endpoint] = [
          'metadata' => $dataset['metadata'],
          'chunks' => $dataset['chunks'],
        ];
      }
    }
    self::store()->set($key, $completed);
    self::cleanupChunks($key, $job, $can_confirm);
  }

  public static function finished(bool $success, array $results, array $operations, string $elapsed): RedirectResponse {
    $key = $results['key'];
    $job = self::required($key);
    if (empty($job['completed'])) {
      \Drupal::logger('workbc')->error('Spreadsheet validation batch was interrupted.');
      $job['errors']['source_file'] = (string) t('Spreadsheet validation was interrupted. Please try again. No data has been written to the SSoT.');
      self::finalize($key, $job, new $job['class']());
    }
    return new RedirectResponse(Url::fromRoute($job['class']::getUploadRouteName(), [], ['query' => ['validation_state' => $key]])->toString());
  }

  public static function completed(string $key, string $class): ?array {
    $job = self::store()->get($key);
    if (!$job || empty($job['completed']) || $job['class'] !== $class) {
      return NULL;
    }
    if (!empty($job['storage']['resubmit_entry']) && !\Drupal::currentUser()->hasPermission('administer ssot settings')) {
      throw new AccessDeniedHttpException();
    }
    return $job['storage'];
  }

  /**
   * Restores the row data needed to build the confirmed SSoT payload.
   */
  public static function restoreDatasets(string $key, string $class): array {
    $job = self::store()->get($key);
    if (!$job || empty($job['completed']) || $job['class'] !== $class ||
        empty($job['storage']['confirmation']) || !empty($job['storage']['rule_errors']) ||
        !isset($job['datasets'])) {
      throw new \RuntimeException('Validated spreadsheet data is no longer available. Please upload the spreadsheet again.');
    }
    $datasets = [];
    foreach ($job['datasets'] as $endpoint => $dataset) {
      $datasets[$endpoint] = $dataset['metadata'] + [
        'rows' => self::rows($key, $endpoint, $dataset['chunks']),
      ];
    }
    return $datasets;
  }

  private static function cleanupChunks(string $key, array $job, bool $keep_rows = FALSE): void {
    foreach ($job['datasets'] as $endpoint => $dataset) {
      for ($index = 0; $index < $dataset['chunks']; $index++) {
        if (!$keep_rows) {
          self::store()->delete("$key:$endpoint:rows:$index");
        }
        self::store()->delete("$key:$endpoint:results:$index");
      }
    }
  }

  public static function delete(string $key): void {
    $job = self::store()->get($key);
    if ($job && isset($job['datasets'])) {
      self::cleanupChunks($key, $job);
    }
    self::store()->delete($key);
  }

}
