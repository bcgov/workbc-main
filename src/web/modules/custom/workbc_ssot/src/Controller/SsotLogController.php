<?php

namespace Drupal\workbc_ssot\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Session\AccountInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Form\FormState;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\user\Entity\User;
use Drupal\workbc_ssot\Plugin\views\field\SsotValidationStatus;
use Drupal\workbc_ssot\SsotUploadForms;
use Drupal\workbc_ssot\SsotUploadLog;
use Drupal\workbc_ssot\SsotUploadBatch;
use Drupal\workbc_ssot\Form\SsotUploadFormBase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Displays and resubmits upload log entries.
 */
class SsotLogController extends ControllerBase {

  /**
   * Loads a log entry or returns a 404.
   */
  private function entry(int $oid, array $fields = []): object {
    $entry = \Drupal::database()->select('workbc_ssot_log', 'l')
      ->fields('l', $fields)
      ->condition('oid', $oid)
      ->execute()->fetchObject();
    if (!$entry) {
      throw new NotFoundHttpException();
    }
    return $entry;
  }

  /**
   * Shows the original entry and its saved validation results.
   */
  public function view(int $oid): array {
    $entry = $this->entry($oid);
    $file = $entry->file_id ? File::load($entry->file_id) : NULL;
    $user = User::load($entry->uid);
    $date_formatter = \Drupal::service('date.formatter');
    $class = SsotUploadForms::formClass($entry->dataset_name);
    $period = $entry->dataset_period
      ? $date_formatter->format($entry->dataset_period, 'custom', $class && (new $class())->getPeriodGranularity() === 'year' ? 'Y' : 'F Y') : '';
    $rows = [
      [$this->t('When'), $date_formatter->format($entry->timestamp, 'medium')],
      [$this->t('Who'), $user ? ['#type' => 'link', '#title' => $user->getDisplayName(), '#url' => $user->toUrl()] : $this->t('Unknown user')],
      [$this->t('Datasheet'), $class ? $this->t($class::getUploadTitle()) : $entry->dataset_name],
      [$this->t('Valid?'), SsotValidationStatus::build($entry->valid, TRUE)],
      [$this->t('Submitted'), $entry->submitted ? $this->t('Yes') : $this->t('No')],
      [$this->t('Latest'), $entry->latest ? $this->t('Yes') : $this->t('No')],
      [$this->t('Period'), $period],
      [$this->t('Notes'), $entry->notes],
      [$this->t('Spreadsheet'), $file && $file->access('download') ? ['#theme' => 'file_link', '#file' => $file] : $this->t('Unavailable')],
      [$this->t('Spreadsheet timestamp'), $entry->file_timestamp ? $date_formatter->format($entry->file_timestamp, 'medium') : ''],
    ];
    foreach ($rows as &$row) {
      if (is_array($row[1])) {
        $row[1] = ['data' => $row[1]];
      }
    }
    unset($row);
    $build = [
      '#cache' => ['max-age' => 0],
      'entry' => ['#type' => 'table', '#rows' => $rows],
    ];
    if ($entry->validation_results === NULL) {
      $build['validation'] = ['#plain_text' => $this->t('Validation results were not recorded for this entry.')];
    }
    else {
      try {
        $snapshot = json_decode($entry->validation_results, TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot) || ($snapshot['version'] ?? NULL) !== 1) {
          throw new \UnexpectedValueException('Unsupported validation snapshot.');
        }
        $build['validation'] = SsotUploadLog::validationDetails($snapshot, $oid);
      }
      catch (\JsonException | \UnexpectedValueException $e) {
        \Drupal::logger('workbc')->error('Invalid validation log @id: @error', ['@id' => $oid, '@error' => $e->getMessage()]);
        $build['validation'] = ['#plain_text' => $this->t('Validation results could not be read. Please refer to the logs.')];
      }
    }
    return $build;
  }

  /**
   * Allows administrators, or uploaders viewing their own validation attempt.
   */
  public function validationAccess(int $oid, AccountInterface $account): AccessResult {
    $entry = $this->entry($oid);
    $class = SsotUploadForms::formClass($entry->dataset_name);
    $allowed = $account->hasPermission('administer ssot settings') ||
      ($account->isAuthenticated() && (int) $entry->uid === (int) $account->id() &&
        $class && (new $class())->access($account)->isAllowed());
    return AccessResult::allowedIf($allowed)->cachePerUser()->cachePerPermissions()->setCacheMaxAge(0);
  }

  /**
   * Loads a page of row summaries or the checks for one row.
   */
  public function validationResults(int $oid, string $dataset, Request $request, ?string $status = NULL, int $page = 0, ?int $row = NULL): array|JsonResponse {
    $entry = $this->entry($oid);
    try {
      $snapshot = json_decode($entry->validation_results ?? '', TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($snapshot) || ($snapshot['version'] ?? NULL) !== 1) {
        throw new \UnexpectedValueException('Unsupported validation snapshot.');
      }
    }
    catch (\JsonException | \UnexpectedValueException $e) {
      \Drupal::logger('workbc')->error('Invalid validation log @id: @error', ['@id' => $oid, '@error' => $e->getMessage()]);
      throw new HttpException(500, 'Validation results could not be read.', $e);
    }
    $table = $snapshot['table_rows'][$dataset] ?? NULL;
    if (!$table || !isset($snapshot['datasets'][$dataset])) {
      throw new NotFoundHttpException();
    }
    if ($row !== NULL) {
      if ($row < $table['first_row'] || $row >= $table['first_row'] + $table['count']) {
        throw new NotFoundHttpException();
      }
      $build = SsotUploadLog::rowDetails($snapshot, $dataset, $row);
    }
    else {
      $groups = SsotUploadLog::rowGroups($snapshot, $dataset);
      if (!isset($groups[$status]) || $page < 0 ||
          ($page > 0 && $page * SsotUploadLog::ROWS_PER_PAGE >= count($groups[$status]))) {
        throw new NotFoundHttpException();
      }
      $build = SsotUploadLog::rowPage($snapshot, $dataset, $status, $page, $oid);
    }
    $build['#cache']['max-age'] = 0;
    $build['#attached']['library'] = ['workbc_ssot/extra.admin', 'workbc_ssot/validation_results'];
    if ($request->query->get('ajax') === '1') {
      $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
      return new JsonResponse(['html' => $html], 200, ['Cache-Control' => 'private, no-store']);
    }
    return $build;
  }

  /**
   * Revalidates an attempt and opens its results or confirmation.
   */
  public function resubmit(int $oid): RedirectResponse {
    $entry = $this->entry($oid, [
      'oid', 'dataset_name', 'dataset_period', 'file_id', 'file_timestamp',
      'notes', 'valid', 'submitted', 'override_errors', 'update_repo',
    ]);
    $class = SsotUploadForms::formClass($entry->dataset_name);
    if (!$class || !SsotUploadLog::canResubmit($entry->valid, (bool) $entry->submitted)) {
      throw new NotFoundHttpException();
    }
    $form_state = new FormState();
    $form_state->setProgrammedBypassAccessCheck(FALSE);
    $form_state->set('resubmit_entry', $entry);
    $file = $entry->file_id ? File::load($entry->file_id) : NULL;
    $file_available = $file && $file->access('download') && is_file($file->getFileUri());
    $values_available = $entry->dataset_period && $entry->file_timestamp &&
      (int) date('Y', $entry->dataset_period) <= (int) date('Y') && $entry->file_timestamp <= time();
    if ($file_available && $values_available) {
      if (SsotUploadFormBase::usesBatchValidation()) {
        $form_state->setValues([
          'year' => (int) date('Y', $entry->dataset_period),
          'month' => (int) date('n', $entry->dataset_period),
          'source_file' => [$file->id()],
          'timestamp' => DrupalDateTime::createFromTimestamp($entry->file_timestamp),
          'notes' => $entry->notes,
          'warn_only' => $entry->valid === 'failure' || (bool) $entry->override_errors,
        ]);
        SsotUploadBatch::start(new $class(), $form_state);
        return batch_process(Url::fromRoute($class::getUploadRouteName()));
      }
      $values = [
        'year' => (int) date('Y', $entry->dataset_period),
        'source_file' => ['fids' => (string) $file->id()],
        'timestamp' => [
          'date' => date('Y-m-d', $entry->file_timestamp),
          'time' => date('H:i:s', $entry->file_timestamp),
        ],
        'notes' => $entry->notes,
        'warn_only' => $entry->valid === 'failure' || $entry->override_errors ? 1 : NULL,
        'op' => (string) $this->t('Submit'),
      ];
      if ((new $class())->getPeriodGranularity() === 'month') {
        $values['month'] = (int) date('n', $entry->dataset_period);
      }
      $form_state->setValues($values);
      \Drupal::formBuilder()->submitForm($class, $form_state);
    }

    $key = Crypt::randomBytesBase64();
    \Drupal::service('tempstore.private')->get('workbc_ssot_resubmit')->set($key, [
      'datasheet' => $entry->dataset_name,
      'storage' => $form_state->get('confirmation') ? $form_state->getStorage() : ['resubmit_entry' => $entry],
    ]);
    return new RedirectResponse(Url::fromRoute($class::getUploadRouteName(), [], [
      'query' => ['resubmit_state' => $key],
    ])->toString());
  }

}
