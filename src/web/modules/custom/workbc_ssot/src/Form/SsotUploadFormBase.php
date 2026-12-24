<?php

namespace Drupal\workbc_ssot\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Datetime\DateHelper;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\workbc_ssot\Routing\SsotUploadAccess;
use Drupal\workbc_ssot\SsotUploadLog;
use Drupal\workbc_ssot\SsotUploadBatch;
use Drupal\workbc_ssot\SsotUploadMemory;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Base class for SSoT spreadsheet upload forms.
 *
 * A concrete form declares a "table of contents" ($toc) mapping each SSoT
 * dataset (endpoint) to a sheet tab, a shape and a set of fields. The base
 * class takes care of the two-step confirmation flow, reading the workbook,
 * validating every dataset, writing to the SSoT API, maintaining `sources`,
 * logging the operation and queueing the repository update.
 *
 * TOC entry schema:
 * @code
 * '<endpoint>' => [
 *   'sheet'     => 'Sheet3',                 // tab title (case-insensitive)
 *   'shape'     => 'record' | 'table',       // scattered cells => 1 row, or rectangular range => N rows
 *   'range'     => 'A5:BC23' | 'A5:BC',    // table only; open end uses the last non-empty row
 *   'write'     => 'replace'                 // DELETE all rows then POST
 *               | ['mode' => 'upsert', 'match' => 'year=eq.{year}&month=eq.{month}'],
 *   'sources'   => 'endpoint' | 'period',    // how to match the existing `sources` row (default by mode)
 *   'crosscheck'=> 'endpoint?year=eq.{prev_year}&month=eq.{prev_month}', // record only, optional
 *   'fill_down' => ['field', ...],           // table only: repeat the previous row's value for blank cells
 *   'fields'    => [                         // in column order for tables
 *     '<field>' => ['cell' => 'B3', 'type' => 'abs', ...rules],   // 'cell' is derived for tables
 *     '<field>' => ['value' => '{year}'],                         // literal / interpolated value
 *     '<field>' => ['type' => 'synthetic', 'callback' => 'methodName'], // computed from the completed row
 *     '<field>' => ['type' => 'abs', 'validators' => ['validatorMethod']], // custom row validations
 *     '<field>' => ['aggregate_validators' => ['validatorMethod']], // dataset-wide field validations
 *     '<placeholder>' => ['type' => 'ignore'],                    // table only: skip one column
 *   ],
 * ]
 * @endcode
 */
abstract class SsotUploadFormBase extends ConfirmFormBase {
  use SsotUploadValidation;

  /**
   * Machine name of this upload, used for the form id.
   */
  protected static string $id;

  /**
   * Human title used in messages, e.g. 'Labour Market Monthly Update'.
   */
  protected static string $title;

  /**
   * Optional label written to `sources.label`. May contain {year} / {month}.
   */
  protected string $label = '';

  /**
   * Optional author written to `sources.author`.
   */
  protected ?string $author = null;

  /**
   * Period definition: granularity ('year' | 'month') and an optional check
   * cell ['sheet' => ..., 'cell' => ..., 'format' => 'excel_date' | 'year'].
   */
  protected array $period = ['granularity' => 'year'];

  /**
   * Table of contents: endpoint => dataset definition.
   */
  protected array $toc = [];

  /**
   * Optional internal path to the page displaying the data, for the success message.
   */
  protected ?string $frontend_path = null;

  /**
   * Cell contents treated as "not available".
   */
  protected array $not_available = ['', '-', '..', 'x', 'n/a', 'na', 'not available'];

  public $descriptions = [
    'abs' => 'Absolute value, positive, no decimals.',
    'num' => 'Numeric value, positive.',
    'pct' => 'Percentage value (0-100), positive, single decimal place.',
    'chg_abs' => 'Change absolute value (+/-), no decimals.',
    'chg_pct' => 'Change percentage (+/-) (0-50), single decimal place.',
    'industry' => 'A known SSoT industry name.',
    'region' => 'A known SSoT region name.',
    'same_sign' => 'Both values agree in numeric sign (+/-).',
    'blank' => 'A blank cell value will be shown as "Not available".',
    'sum' => 'The sum of the cell values matches the total value.',
    'equal' => 'Both values are equal.',
    'crosscheck_value' => 'The value matches the given cell\'s prior month value.',
    'crosscheck_change_abs' => 'The value matches the absolute difference between the given cell\'s current and prior month value.',
    'crosscheck_change_pct' => 'The value matches the percentage difference between the given cell\'s current and prior month value.',
    'skill' => 'A known SSoT skill name.',
    'interest' => 'A comma-separated list of known occupational interests.',
    'teer' => 'A known TEER category (0-5).',
    'similarity' => 'A similarity level (high or medium).',
    'importance' => 'An importance level (Not required, Less important, Important, Very Important or Extremely Important).',
    'proficiency' => 'A proficiency level (Not required, Basic proficiency, Medium proficiency or High proficiency).',
    'noc' => 'A known SSoT NOC code (a leading # is removed).',
  ];

  // Runtime state restored from form state on the confirmation step.
  protected ?array $datasets = null;
  protected ?array $crosschecks = null;
  protected ?array $context = null;

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ssot_' . static::$id . '_form';
  }

  public static function getUploadId(): string {
    return static::$id;
  }

  public static function getUploadTitle(): string {
    return static::$title;
  }

  public static function getUploadRouteName(): string {
    return 'workbc_ssot.' . static::$id;
  }

  public function getPeriodGranularity(): string {
    return $this->period['granularity'];
  }

  public static function usesBatchValidation(): bool {
    return defined('WORKBC_SSOT_BATCH_VALIDATION') && WORKBC_SSOT_BATCH_VALIDATION;
  }

  /**
   * Checks access to this sheet's upload route.
   */
  public function access(AccountInterface $account): AccessResult {
    return AccessResult::allowedIfHasPermissions($account, [
      SsotUploadAccess::ADMIN_PERMISSION,
      SsotUploadAccess::SHEET_PERMISSION_PREFIX . static::$id,
    ], 'OR');
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Are you sure you want to submit this update?');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute($this->getRouteName());
  }

  /**
   * Route name of this form, used for the cancel link.
   */
  protected function getRouteName(): string {
    return static::getUploadRouteName();
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    $resolved_ranges = [];
    foreach ($this->toc as $endpoint => $entry) {
      if (isset($entry['range']) && preg_match('/^[A-Z]+[1-9][0-9]*:[A-Z]+$/', $entry['range'])) {
        $resolved_ranges[] = $endpoint . ': ' . $this->datasets[$endpoint]['range'];
      }
    }
    $arguments = [
      '@datasets' => implode(', ', array_keys($this->toc)),
      '@period' => $this->periodLabel($this->context),
    ];
    if ($resolved_ranges) {
      $arguments['@ranges'] = implode('; ', $resolved_ranges);
      return $this->t('This action will update the SSoT dataset(s) <strong>@datasets</strong> for <strong>@period</strong>. Resolved ranges: @ranges.', $arguments);
    }
    return $this->t('This action will update the SSoT dataset(s) <strong>@datasets</strong> for <strong>@period</strong>.', $arguments);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $request = \Drupal::request();
    if ($request->query->has('validation_state') && !$form_state->get('validation_key')) {
      $key = $request->query->get('validation_state');
      $saved = is_string($key) ? SsotUploadBatch::completed($key, static::class) : NULL;
      if (!$saved) {
        throw new NotFoundHttpException();
      }
      $form_state->setStorage($saved);
      $form_state->set('validation_key', $key);
      foreach ($form_state->get('validation_snapshot')['errors'] ?? [] as $message) {
        if (!$form_state->get('confirmation')) {
          $this->messenger()->addError($message);
        }
      }
    }
    if (($request->query->has('resubmit_state') || $form_state->get('resubmit_key') || $form_state->get('resubmit_entry')) &&
        !\Drupal::currentUser()->hasPermission(SsotUploadAccess::ADMIN_PERMISSION)) {
      throw new NotFoundHttpException();
    }
    if ($request->query->has('resubmit_state') && !$form_state->get('resubmit_key')) {
      $key = $request->query->get('resubmit_state');
      if (!is_string($key)) {
        throw new NotFoundHttpException();
      }
      $saved = \Drupal::service('tempstore.private')->get('workbc_ssot_resubmit')->get($key);
      if (!$saved || $saved['datasheet'] !== static::$id) {
        throw new NotFoundHttpException();
      }
      $form_state->setStorage($saved['storage']);
      $form_state->set('resubmit_key', $key);
    }
    if ($form_state->get('resubmit_key') || $form_state->get('validation_key')) {
      $form['#cache']['max-age'] = 0;
    }

    // Confirmation step.
    if ($form_state->get('confirmation')) {
      if ($form_state->get('rule_errors')) {
        $form['validation_results'] = SsotUploadLog::validationDetails($form_state->get('validation_snapshot'), $form_state->get('log_id'));
        $form['cancel'] = [
          '#type' => 'submit',
          '#value' => $this->t('Cancel'),
        ];
        return $form;
      }
      $this->datasets = $form_state->get('datasets');
      $this->crosschecks = $form_state->get('crosschecks');
      $this->context = $form_state->get('context');
      $parent_form = parent::buildForm($form, $form_state);
      $parent_form['validation_results'] = SsotUploadLog::validationDetails($form_state->get('validation_snapshot') ?? [], $form_state->get('log_id'));
      $entry = $form_state->get('resubmit_entry');
      $parent_form['repo'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Update SSoT repo'),
        '#default_value' => $this->updateRepoDefault($entry),
        '#description' => $this->t('Uncheck this box if the <code>workbc-ssot</code> repo should NOT be updated with the spreadsheet you are uploading now. For example, if you are testing the upload functionality with a throwaway spreadsheet that should not be saved in the SSoT.'),
      ];
      return $parent_form;
    }

    $form['year'] = [
      '#type' => 'number',
      '#title' => $this->t('Year'),
      '#required' => true,
      '#default_value' => idate('Y'),
      '#max' => idate('Y'),
      '#min' => idate('Y') - 5
    ];

    if ($this->period['granularity'] === 'month') {
      $form['month'] = [
        '#type' => 'select',
        '#title' => $this->t('Month'),
        '#required' => true,
        '#default_value' => idate('m'),
        '#options' => DateHelper::monthNames(true)
      ];
    }

    $form['#attributes']['enctype'] = 'multipart/form-data';
    $form['source_file'] = [
      '#type' => 'managed_file',
      '#name' => 'source_file',
      '#title' => $this->t('@title Spreadsheet', ['@title' => static::$title]),
      '#required' => true,
      '#description' => $this->t('Please upload your @title spreadsheet (Excel .xlsx format).', ['@title' => static::$title]),
      '#upload_validators' => ['FileExtension' => ['extensions' => 'xlsx']],
      '#upload_location' => 'private://ssot/',
      '#progress_indicator' => 'throbber',
    ];

    $form['timestamp'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Timestamp'),
      '#required' => true,
      '#default_value' => new DrupalDateTime(),
      '#date_year_range' => '2020:+0',
      '#description' => $this->t('Please provide the timestamp of the spreadsheet, as it appears in your File Explorer.'),
    ];

    $form['notes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Notes'),
      '#description' => $this->t('Please provide any additional notes or comments, including the work ticket number. Limited to 250 characters.'),
      '#attributes' => [
        'maxlength' => 250,
      ]
    ];

    $form['warn_only'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore validation errors'),
      '#default_value' => FALSE,
      '#description' => $this->t('Check this box to allow submission despite validation rule errors. Errors are shown as warnings on the confirmation screen.'),
    ];

    $form['submit_upload'] = [
      '#type' => 'submit',
      '#value' => $this->t('Submit')
    ];
    if ($entry = $form_state->get('resubmit_entry')) {
      $file = $entry->file_id ? File::load($entry->file_id) : NULL;
      $file_available = $file && $file->access('download') && is_file($file->getFileUri());
      if ($file_available) {
        $form['source_file']['#default_value'] = [$file->id()];
      }
      else {
        $form['source_file']['#description'] = $this->t('The original spreadsheet is unavailable. Please upload a spreadsheet to continue.');
      }
      if ($entry->dataset_period) {
        $form['year']['#default_value'] = (int) date('Y', $entry->dataset_period);
        $form['year']['#min'] = min($form['year']['#min'], $form['year']['#default_value']);
        if (isset($form['month'])) {
          $form['month']['#default_value'] = (int) date('n', $entry->dataset_period);
        }
      }
      if ($entry->file_timestamp) {
        $form['timestamp']['#default_value'] = DrupalDateTime::createFromTimestamp($entry->file_timestamp);
      }
      $period_and_timestamp_ready = $entry->dataset_period && $entry->file_timestamp &&
        $form['year']['#default_value'] <= $form['year']['#max'] && $entry->file_timestamp <= time();
      if (!$period_and_timestamp_ready) {
        $form['resubmit_missing_values'] = [
          '#type' => 'container',
          '#plain_text' => $this->t('The original period or spreadsheet timestamp is unavailable or invalid. Please check these values before submitting.'),
        ];
      }
      $form['notes']['#default_value'] = $entry->notes;
      $form['warn_only']['#default_value'] = $entry->valid === 'failure' || (bool) $entry->override_errors;
      $form['#cache']['max-age'] = 0;
    }
    if ($values = $form_state->get('validation_values')) {
      $form['year']['#default_value'] = $values['year'];
      $form['year']['#min'] = min($form['year']['#min'], (int) $values['year']);
      if (isset($form['month'])) {
        $form['month']['#default_value'] = $values['month'];
      }
      $form['source_file']['#default_value'] = $values['source_file'];
      $form['timestamp']['#default_value'] = $values['timestamp'];
      $form['notes']['#default_value'] = $values['notes'];
      $form['warn_only']['#default_value'] = (bool) $values['warn_only'];
      $form['#cache']['max-age'] = 0;
    }

    return $form;
  }

  /**
   * Default state of the "Update SSoT repo" checkbox: on in production and
   * test only, unless the resubmitted log entry was confirmed without a
   * repository update.
   */
  protected function updateRepoDefault(?object $entry): bool {
    return in_array(getenv('PROJECT_ENVIRONMENT'), ['aws-prod', 'aws-test'], TRUE) && ($entry->update_repo ?? TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    // Don't validate on ajax request.
    if (\Drupal::request()->request->get('_drupal_ajax')) {
      return;
    }
    $trigger = $form_state->getTriggeringElement();
    if (in_array($trigger['#name'] ?? '', ['source_file_upload_button', 'source_file_remove_button'], TRUE)) {
      return;
    }

    // Don't validate on confirmation step.
    if ($form_state->get('confirmation')) {
      return;
    }

    $form_state->set('log_id', NULL);
    $form_state->set('rule_errors', FALSE);
    $form_state->set('batch_validation', FALSE);
    $form_state->set('validation_snapshot', ['version' => 1, 'datasets' => [], 'errors' => [], 'validation_counts' => []]);
    if (self::usesBatchValidation() && !$form_state->isProgrammed() && !$form_state->getErrors()) {
      $form_state->set('batch_validation', TRUE);
      return;
    }
    try {
      if (!$form_state->getErrors()) {
        $this->validateUpload($form_state);
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('workbc')->error('Error validating @sheet: @error', [
        '@sheet' => static::$id, '@error' => $e->getMessage(),
      ]);
      $form_state->setErrorByName('source_file', $this->t('Could not validate the spreadsheet. @advice No SSoT data was written.', ['@advice' => $this->ssotFailureAdvice($e)]));
    }
    SsotUploadMemory::measure('validation_snapshot_finalization', fn() => $this->recordValidationAttempt($form_state), $this->memoryContext($form_state));
  }

  /**
   * Read and validate the workbook directly, using the same batch primitives.
   */
  protected function validateUpload(FormStateInterface $form_state): void {
    SsotUploadMemory::measure(
      'workbook_preparation',
      fn() => $this->prepareValidation($form_state),
      $this->memoryContext($form_state, 'all', fn(): int => array_sum(array_map(
        static fn(array $dataset): int => count($dataset['rows']),
        $form_state->get('datasets') ?? []
      )))
    );
    if ($form_state->getErrors()) {
      return;
    }
    foreach ($form_state->get('datasets') as $endpoint => $dataset) {
      try {
        $validated = $this->validateDatasetRows($endpoint, $dataset, $form_state->get('crosschecks')[$endpoint] ?? NULL, (bool) $form_state->getValue('warn_only'));
        $aggregate = SsotUploadMemory::measure(
          'dataset_aggregate_validation',
          fn() => $this->validateDatasetAggregate($endpoint, $dataset['rows'], (bool) $form_state->getValue('warn_only')),
          $this->memoryContext($form_state, $endpoint, count($dataset['rows']))
        );
        array_push($validated['results'], ...$aggregate);
        $validated['applied'] += count($aggregate);
        $this->storeValidationResults($form_state, $endpoint, $dataset, $validated);
      }
      catch (\LogicException | \UnexpectedValueException $e) {
        \Drupal::logger('workbc')->error('Error validating @endpoint: @error', [
          '@endpoint' => $endpoint, '@error' => $e->getMessage(),
        ]);
        $form_state->setErrorByName('source_file', $this->t('Could not validate dataset @endpoint from tab "@tab". @advice No SSoT data was written.', [
          '@endpoint' => $endpoint, '@tab' => $this->toc[$endpoint]['sheet'], '@advice' => $this->ssotFailureAdvice($e),
        ]));
        return;
      }
    }
    $this->finishValidation($form_state);
  }

  /**
   * Returns identifying details for upload-stage memory measurements.
   */
  protected function memoryContext(FormStateInterface $form_state, string $endpoint = 'all', int|string|\Closure|null $rows = NULL): array {
    return [
      'datasheet' => static::$id,
      'attempt' => $form_state->get('log_id'),
      'endpoint' => $endpoint,
      'rows' => $rows ?? 'unknown',
    ];
  }

  /**
   * Checks the workbook and extracts normalized datasets before rule validation.
   */
  public function prepareValidation(FormStateInterface $form_state): void {
    // Don't validate on missing file.
    if (empty($form_state->getValue('source_file'))) {
      $form_state->setErrorByName('source_file', $this->t('A spreadsheet is required.'));
      return;
    }
    $file = File::load(reset($form_state->getValue('source_file')));
    if (empty($file)) {
      $form_state->setErrorByName('source_file', $this->t('The uploaded spreadsheet could not be found.'));
      return;
    }

    // Check that the file date is not in the future.
    if ($form_state->getValue('timestamp')->getTimestamp() > time()) {
      $form_state->setErrorByName('timestamp', $this->t('❌ The spreadsheet timestamp cannot be in the future. Please correct the date/time in this field.'));
      return;
    }

    // Check that the file is a spreadsheet.
    $path = \Drupal::service('file_system')->realpath($file->getFileUri());
    $name = basename($path);
    try {
      $spreadsheet = IOFactory::load($path);
    }
    catch (\Exception $e) {
      \Drupal::logger('workbc')->error('Error validating @name: @error', [
        '@name' => $name, '@error' => $e->getMessage()
      ]);
      $form_state->setErrorByName('source_file', $this->t('❌ This spreadsheet file is likely invalid. Please refer to the logs for more information.'));
      return;
    }

    // Build the period context from the form values.
    $context = $this->buildContext(
      intval($form_state->getValue('year')),
      $this->period['granularity'] === 'month' ? intval($form_state->getValue('month')) : null
    );

    // Check that all the tabs we need are present.
    $sheets = [];
    $needed = array_unique(array_merge(
      array_column($this->toc, 'sheet'),
      !empty($this->period['check']) ? [$this->period['check']['sheet']] : []
    ));
    foreach ($needed as $title) {
      $sheet = $this->findSheet($spreadsheet, $title);
      if (empty($sheet)) {
        $form_state->setErrorByName('source_file', $this->t("❌ Tab \"@tab\" is not found. Please ensure that the spreadsheet contains a tab called \"@tab\".", [
          '@tab' => $title
        ]));
        return;
      }
      $sheets[$title] = $sheet;
    }

    // Compare the sheet date (if any) with the form period.
    if (!empty($this->period['check'])) {
      $check = $this->period['check'];
      try {
        $value = $sheets[$check['sheet']]->getCell($check['cell'])->getCalculatedValue();
        if ($check['format'] === 'excel_date') {
          $date = ExcelDate::excelToDateTimeObject($value);
          $sheet_year = intval($date->format('Y'));
          $sheet_month = intval($date->format('n'));
        }
        else {
          if (!is_numeric($value)) {
            throw new \TypeError('Not a year');
          }
          $sheet_year = intval($value);
          $sheet_month = null;
        }
      }
      catch (\Throwable $e) {
        $form_state->setErrorByName('source_file', $this->t('❌ Invalid date in cell @cell. Please check you are uploading the correct spreadsheet.', [
          '@cell' => $check['cell']
        ]));
        return;
      }
      if ($sheet_year != $context['year']) {
        $form_state->setErrorByName('year', $this->t('❌ The selected year does not match the date in cell @cell. Please check you are uploading the correct spreadsheet.', [
          '@cell' => $check['cell']
        ]));
        return;
      }
      if (!is_null($context['month']) && !is_null($sheet_month) && $sheet_month != $context['month']) {
        $form_state->setErrorByName('month', $this->t('❌ The selected month does not match the date in cell @cell. Please check you are uploading the correct spreadsheet.', [
          '@cell' => $check['cell']
        ]));
        return;
      }
    }

    // Read every dataset once, before row processing starts.
    $datasets = [];
    $crosschecks = [];
    foreach ($this->toc as $endpoint => $entry) {
      $sheet = $sheets[$entry['sheet']];
      try {
        $datasets[$endpoint] = $this->readDataset($sheet, $entry, $context);
      }
      catch (\UnderflowException $e) {
        $form_state->setErrorByName('source_file', $this->t('❌ No data found in range @range on tab "@tab" for dataset @endpoint.', [
          '@range' => $entry['range'], '@tab' => $entry['sheet'], '@endpoint' => $endpoint,
        ]));
        return;
      }
      catch (\Exception $e) {
        \Drupal::logger('workbc')->error('Error reading @endpoint from @name: @error', [
          '@endpoint' => $endpoint, '@name' => $name, '@error' => $e->getMessage()
        ]);
        $form_state->setErrorByName('source_file', $this->t('❌ Could not read dataset @endpoint from tab "@tab". Please refer to the logs for more information.', [
          '@endpoint' => $endpoint, '@tab' => $entry['sheet']
        ]));
        return;
      }

      if (!empty($entry['crosscheck'])) {
        $crosscheck = $this->readSsotRows($this->interpolate($entry['crosscheck'], $context));
        if (count($crosscheck) > 1) {
          throw new \UnexpectedValueException('The SSoT crosscheck returned more than one monthly record.');
        }
        $fields = array_unique(array_merge(
          array_column($entry['fields'], 'crosscheck_value'),
          array_column($entry['fields'], 'crosscheck_change_abs'),
          array_column($entry['fields'], 'crosscheck_change_pct')
        ));
        foreach ($crosscheck as $row) {
          foreach ($fields as $field) {
            if (!array_key_exists($field, $row) || ($row[$field] !== NULL && !is_numeric($row[$field]))) {
              throw new \UnexpectedValueException("The SSoT crosscheck contains an invalid $field value.");
            }
          }
        }
        $crosschecks[$endpoint] = !empty($crosscheck) ? reset($crosscheck) : null;
      }
    }
    $spreadsheet->disconnectWorksheets();
    $form_state->set('datasets', $datasets);
    $form_state->set('crosschecks', $crosschecks);
    $form_state->set('context', $context);
    $form_state->set('file_id', $file->id());
    $form_state->set('notes', $form_state->getValue('notes'));
    $form_state->set('timestamp', $form_state->getValue('timestamp')->getTimestamp());
  }

  /**
   * Validates a complete record or a chunk of table rows.
   */
  public function validateDatasetRows(string $endpoint, array $dataset, ?array $crosscheck, bool $ignore_errors): array {
    $entry = $this->toc[$endpoint];
    $rules = $this->fieldRules($entry);
    $sheet_label = count($this->toc) > 1 ? $entry['sheet'] : '';
    $results = [];
    $total = 0;
    foreach ($dataset['rows'] as $i => $row) {
      $number = $entry['shape'] === 'table' ? $dataset['first_row'] + $i : NULL;
      $applied = 0;
      $checks = $this->validateRules($rules, $row, $number === NULL ? $crosscheck : NULL, $number, $sheet_label, false, $applied, $ignore_errors, $number !== NULL);
      foreach ($checks as $check) {
        $results[] = [
          'result' => $check['result'], 'message' => (string) $check['message'],
        ] + ($number !== NULL ? ['row' => $number] : []) + array_intersect_key($check, ['overridden' => TRUE]);
      }
      $total += $applied;
    }
    return ['results' => $results, 'applied' => $total];
  }

  public function validateDatasetAggregate(string $endpoint, array $rows, bool $ignore_errors): array {
    return array_map(static fn($result) => [
      'result' => $result['result'], 'message' => (string) $result['message'],
    ] + array_intersect_key($result, ['overridden' => TRUE, 'scope' => TRUE]),
      $this->validateAggregateRules($this->fieldRules($this->toc[$endpoint]), $rows, $ignore_errors));
  }

  public function storeValidationResults(FormStateInterface $form_state, string $endpoint, array $dataset, array $validated): void {
    $snapshot = $form_state->get('validation_snapshot');
    if ($this->toc[$endpoint]['shape'] === 'table') {
      $snapshot['table_rows'][$endpoint] = ['first_row' => $dataset['first_row'], 'count' => $validated['row_count'] ?? count($dataset['rows'])];
    }
    $snapshot['datasets'][$endpoint] = $this->validationDetailsToRetain($validated['results']);
    $snapshot['successes_summarized'] = TRUE;
    $snapshot['validation_counts'][$endpoint] = $validated['applied'];
    $form_state->set('validation_snapshot', $snapshot);
  }

  /**
   * Retains detailed failures and warnings while keeping aggregate results.
   */
  public function validationDetailsToRetain(array $results): array {
    return array_values(array_filter($results, static fn(array $result): bool =>
      ($result['scope'] ?? NULL) === 'aggregate' || $result['result'] !== 'success'
    ));
  }

  public function finishValidation(FormStateInterface $form_state): void {
    foreach ($form_state->get('validation_snapshot')['datasets'] as $results) {
      if (in_array('error', array_column($results, 'result'), TRUE)) {
        $form_state->set('rule_errors', TRUE);
        $form_state->set('datasets', NULL);
        return;
      }
    }
  }

  /**
   * Persist a single explicit validation attempt, including early failures.
   */
  public function recordValidationAttempt(FormStateInterface $form_state, bool $pending = FALSE): void {
    $snapshot = $form_state->get('validation_snapshot');
    $snapshot['errors'] = array_values(array_map('strval', $form_state->getErrors()));
    if ($form_state->get('rule_errors')) {
      $snapshot['errors'][] = (string) $this->t('Please re-upload the sheet once the errors have been corrected.');
    }
    $has_errors = FALSE;
    $overridden = FALSE;
    foreach ($snapshot['datasets'] as $results) {
      $has_errors = $has_errors || in_array('error', array_column($results, 'result'), TRUE);
      $overridden = $overridden || array_column($results, 'overridden');
    }
    $valid = $snapshot['errors'] || $has_errors ? 'failure' : ($overridden ? 'overridden' : 'success');

    $fids = $form_state->getValue('source_file');
    $file = is_array($fids) && $fids ? File::load(reset($fids)) : NULL;
    if ($file) {
      $file->setPermanent();
      $file->save();
    }
    $year = $form_state->getValue('year');
    $month = $this->period['granularity'] === 'month' ? $form_state->getValue('month') : NULL;
    $period = is_numeric($year) && (int) $year > 0 && ($month === NULL || (is_numeric($month) && (int) $month >= 1 && (int) $month <= 12))
      ? $this->buildContext((int) $year, $month === NULL ? NULL : (int) $month)['log_period'] : 0;
    $timestamp = $form_state->getValue('timestamp');
    $connection = \Drupal::database();
    $fields = [
      'uid' => \Drupal::currentUser()->id(),
      'timestamp' => \Drupal::time()->getRequestTime(),
      'dataset_name' => static::$id,
      'dataset_period' => $period,
      'file_id' => $file ? $file->id() : 0,
      'file_timestamp' => $timestamp instanceof \DateTimeInterface || $timestamp instanceof \Drupal\Component\Datetime\DateTimePlus ? $timestamp->getTimestamp() : 0,
      'notes' => (string) ($form_state->getValue('notes') ?? ''),
      'valid' => $pending ? NULL : $valid,
      'validation_results' => $pending ? NULL : json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
      'submitted' => 0,
      'override_errors' => (int) (bool) $form_state->getValue('warn_only'),
      'latest' => 0,
    ];
    $id = $form_state->get('log_id');
    if ($id) {
      unset($fields['timestamp']);
      $updated = $connection->update('workbc_ssot_log')->fields($fields)
        ->condition('oid', $id)->condition('uid', \Drupal::currentUser()->id())->condition('submitted', 0)->execute();
      if (!$updated) {
        throw new \RuntimeException('Could not update the validation attempt.');
      }
    }
    else {
      $id = $connection->insert('workbc_ssot_log')->fields($fields)->execute();
    }
    if ($file && !$form_state->get('log_id')) {
      \Drupal::service('file.usage')->add($file, 'workbc_ssot', 'upload_log', $id);
    }
    $form_state->set('validation_snapshot', $snapshot);
    $form_state->set('log_id', $id);
    \Drupal\Core\Cache\Cache::invalidateTags(['rendered', 'workbc_ssot_log']);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    if (!$form_state->get('confirmation')) {
      if ($form_state->get('batch_validation')) {
        SsotUploadBatch::start($this, $form_state);
        return;
      }
      $form_state->setRebuild(true);
      $form_state->set('confirmation', true);
      return;
    }
    if ($form_state->get('rule_errors')) {
      if ($key = $form_state->get('validation_key')) {
        SsotUploadBatch::delete($key);
      }
      if ($key = $form_state->get('resubmit_key')) {
        \Drupal::service('tempstore.private')->get('workbc_ssot_resubmit')->delete($key);
      }
      $form_state->setRedirect($this->getRouteName());
      return;
    }

    $this->datasets = $form_state->get('datasets');
    $this->context = $context = $form_state->get('context');
    $year = $context['year'];
    $month = $context['month'] ?? 1;
    $ssot_date = date('Y/m/d H:i', $form_state->get('timestamp'));
    $ssot_period = $context['ssot_period'];
    $file = File::load($form_state->get('file_id'));
    $update_repo = (bool) $form_state->getValue('repo');
    $written = [];

    try {
      $log_id = $form_state->get('log_id');
      if (!$log_id) {
        throw new \LogicException('The validation attempt is missing from the upload log.');
      }
      $validation_key = $form_state->get('validation_key');
      $payload = SsotUploadMemory::measure('ssot_payload_assembly', function () use ($ssot_period, $ssot_date, $file, $context, $validation_key): array {
        if ($validation_key) {
          $this->datasets = SsotUploadBatch::restoreDatasets($validation_key, static::class);
        }
        $source_metadata = [];
        foreach ($this->toc as $endpoint => $entry) {
          $source_metadata[$endpoint] = $this->sourceMetadata($endpoint, $entry, $this->datasets[$endpoint]);
        }
        $upload = ['datasets' => []];
        foreach ($this->toc as $endpoint => $entry) {
          $rows = $this->prepareRows($entry, $this->datasets[$endpoint]['rows']);
          $source = [
            'period' => $ssot_period,
            'date' => $ssot_date,
            'filename' => $file->getFilename(),
            'endpoint' => $endpoint,
            'sheet' => $entry['sheet'],
            'range' => $source_metadata[$endpoint]['range'],
            'label' => $this->interpolate($this->label, $context),
          ];
          if (!is_null($this->author)) {
            $source['author'] = $this->author;
          }
          $upload['datasets'][] = ['endpoint' => $endpoint, 'rows' => $rows, 'source' => $source];
        }
        return ['upload' => $upload, 'source_metadata' => $source_metadata];
      }, $this->memoryContext($form_state, 'all', fn(): int => array_sum(array_map(
        static fn(array $dataset): int => count($dataset['rows']),
        $this->datasets ?? []
      ))));
      $upload = $payload['upload'];
      $source_metadata = $payload['source_metadata'];
      $row_count = array_sum(array_map(static fn(array $dataset): int => count($dataset['rows']), $this->datasets));
      if (!SsotUploadMemory::measure(
        'ssot_write_and_assessment',
        fn() => $this->applyAndAssessSsotUpload($upload, (int) $log_id),
        $this->memoryContext($form_state, 'all', $row_count)
      )) {
        return;
      }
      $written = array_keys($this->toc);

      // Mark this validation attempt as submitted.
      /** @var \Drupal\Core\Database\Connection $connection */
      $connection = \Drupal::service('database');
      $log_period = $context['log_period'];
      $lock_name = 'workbc_ssot_log:' . static::$id . ':' . $log_period;
      $lock = \Drupal::lock();
      if (!$lock->acquire($lock_name)) {
        throw new \RuntimeException('Could not lock the upload log for this datasheet and period.');
      }
      try {
        $transaction = $connection->startTransaction();
        try {
          $updated = $connection->update('workbc_ssot_log')
            ->fields(['submitted' => 1, 'latest' => 1, 'update_repo' => (int) $update_repo])
            ->condition('oid', $log_id)
            ->condition('dataset_name', static::$id)
            ->condition('submitted', 0)
            ->execute();
          if ($updated !== 1) {
            throw new \LogicException('The validation attempt could not be marked as submitted.');
          }
          $connection->update('workbc_ssot_log')
            ->fields(['latest' => 0])
            ->condition('dataset_name', static::$id)
            ->condition('dataset_period', $log_period)
            ->condition('submitted', 1)
            ->condition('oid', $log_id, '<>')
            ->execute();
          $transaction->commitOrRelease();
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }
      }
      finally {
        $lock->release($lock_name);
      }

      // Enqueue a job to update the SSoT repo.
      if ($update_repo) {
        \Drupal::queue('ssot_uploader')->createItem([
          'file_id' => $form_state->get('file_id'),
          'month' => $month,
          'year' => $year,
          'notes' => $form_state->get('notes'),
          'uid' => \Drupal::currentUser()->id(),
          'date' => $ssot_date,
          'label' => $this->interpolate($this->label, $context),
          'author' => $this->author,
          'datasets' => array_values($source_metadata),
        ]);
      }

      $period_label = $this->periodLabel($context);
      if (!empty($this->frontend_path)) {
        $query = ['year' => $year];
        if (!is_null($context['month'])) {
          $query['month'] = $month;
        }
        \Drupal::messenger()->addMessage($this->t('@title successfully updated for <strong>@period</strong>. <a href="@url">Click here</a> to see it!', [
          '@title' => static::$title,
          '@period' => $period_label,
          '@url' => Url::fromUri('internal:' . $this->frontend_path, ['query' => $query])->toString()
        ]));
      }
      else {
        \Drupal::messenger()->addMessage($this->t('@title successfully updated for <strong>@period</strong>.', [
          '@title' => static::$title,
          '@period' => $period_label,
        ]));
      }
      \Drupal::logger('workbc')->info('@title successfully updated for <strong>@period</strong> (@datasets) with file <a href="@uri">@filename</a>.', [
        '@title' => static::$title,
        '@period' => $period_label,
        '@datasets' => implode(', ', $written),
        '@uri' => \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri()),
        '@filename' => $file->getFilename(),
      ]);

      \Drupal\Core\Cache\Cache::invalidateTags(['rendered', 'workbc_ssot_log']);
    }
    catch (\Throwable $e) {
      \Drupal::messenger()->addError($this->t('An error occurred while updating @title. Datasets written and verified: @written. @advice Do not resubmit until an administrator has checked the SSoT data and upload log.', [
        '@title' => static::$title,
        '@written' => empty($written) ? $this->t('none') : implode(', ', $written),
        '@advice' => $this->ssotFailureAdvice($e),
      ]));
      \Drupal::logger('workbc')->error($e->getMessage());
    }
    finally {
      if ($key = $form_state->get('resubmit_key')) {
        \Drupal::service('tempstore.private')->get('workbc_ssot_resubmit')->delete($key);
        $form_state->setRedirect($this->getRouteName());
      }
      if ($key = $form_state->get('validation_key')) {
        SsotUploadBatch::delete($key);
        $form_state->setRedirect($this->getRouteName());
      }
    }
  }

  /**
   * Build the period context used for interpolation and persistence.
   */
  protected function buildContext(int $year, ?int $month): array {
    $context = [
      'year' => $year,
      'month' => $month,
      'prev_year' => is_null($month) ? $year - 1 : ($month == 1 ? $year - 1 : $year),
      'prev_month' => is_null($month) ? null : ($month == 1 ? 12 : $month - 1),
    ];
    $m = str_pad(strval($month ?? 1), 2, '0', STR_PAD_LEFT);
    $context['ssot_period'] = "$year/$m/01 08:00";
    $context['log_period'] = \DateTime::createFromFormat('d-m-Y H:i:s', "01-$m-$year 00:00:00")->getTimestamp();
    return $context;
  }

  /**
   * Human-readable period, e.g. "May 2026" or "2026".
   */
  protected function periodLabel(array $context): string {
    if (!is_null($context['month'])) {
      return DateHelper::monthNames(true)[$context['month']] . ' ' . $context['year'];
    }
    return strval($context['year']);
  }

  /**
   * Replace {year}, {month}, {prev_year}, {prev_month} placeholders.
   */
  protected function interpolate(?string $template, array $context): ?string {
    if (is_null($template)) {
      return null;
    }
    return preg_replace_callback('/\{(\w+)\}/', function ($m) use ($context) {
      return array_key_exists($m[1], $context) ? strval($context[$m[1]]) : $m[0];
    }, $template);
  }

  /**
   * Find a worksheet by title, case-insensitively.
   */
  protected function findSheet(Spreadsheet $spreadsheet, string $title): ?Worksheet {
    foreach ($spreadsheet->getAllSheets() as $sheet) {
      if (strcasecmp($sheet->getTitle(), $title) === 0) {
        return $sheet;
      }
    }
    return null;
  }

  /**
   * Return the column and starting row boundaries of a table range.
   */
  protected function tableRangeBoundaries(string $range): array {
    if (preg_match('/^([A-Z]+)([1-9][0-9]*):([A-Z]+)$/', $range, $matches)) {
      $range .= $matches[2];
    }
    $bounds = Coordinate::rangeBoundaries($range);
    if ($bounds[0][0] > $bounds[1][0] || $bounds[0][1] > $bounds[1][1]) {
      throw new \LogicException("Invalid table range $range.");
    }
    return $bounds;
  }

  /**
   * Resolve an open range using calculated values in its declared columns.
   */
  protected function resolveTableRange(Worksheet $sheet, string $range): string {
    if (!preg_match('/^([A-Z]+)([1-9][0-9]*):([A-Z]+)$/', $range, $matches)) {
      return $range;
    }
    [[$first_column, $first_row], [$last_column]] = $this->tableRangeBoundaries($range);
    $last_row = null;
    foreach ($sheet->getCoordinates(false) as $coordinate) {
      [$column_index, $row] = Coordinate::indexesFromString($coordinate);
      if ($row < $first_row || $column_index < $first_column || $column_index > $last_column ||
          ($last_row !== null && $row <= $last_row)) {
        continue;
      }
      $value = $sheet->getCell($coordinate)->getCalculatedValue();
      if ($value !== null && (!is_string($value) || trim($value) !== '')) {
        $last_row = $row;
      }
    }
    if ($last_row === null) {
      throw new \UnderflowException("No data found in range $range.");
    }
    return $range . $last_row;
  }

  /**
   * Build metadata shared by the sources record and upload queue.
   */
  protected function sourceMetadata(string $endpoint, array $entry, array $dataset): array {
    $range = $dataset['range'] ?? ($entry['range'] ?? null);
    if ($range !== null && preg_match('/^[A-Z]+[1-9][0-9]*:[A-Z]+$/', $range)) {
      throw new \LogicException("Missing resolved range for $endpoint.");
    }
    $write = is_array($entry['write'] ?? null) ? $entry['write'] : ['mode' => $entry['write'] ?? 'replace'];
    return [
      'endpoint' => $endpoint,
      'sheet' => $entry['sheet'],
      'range' => $range,
      'match' => $entry['sources'] ?? ($write['mode'] === 'upsert' ? 'period' : 'endpoint'),
    ];
  }

  /**
   * Field rules for a TOC entry, with 'cell' derived from the range for tables.
   */
  protected function fieldRules(array $entry): array {
    $fields = $entry['fields'];
    foreach ($fields as $key => $rule) {
      if (($rule['type'] ?? null) === 'synthetic' &&
        (!isset($rule['callback']) || !is_string($rule['callback']) ||
          !method_exists($this, $rule['callback']) || !is_callable([$this, $rule['callback']]) ||
          array_diff(array_keys($rule), ['type', 'callback', 'validators', 'aggregate_validators', 'warn_only']))) {
        throw new \LogicException("Invalid synthetic field definition for $key.");
      }
      if (($rule['type'] ?? null) === 'ignore' &&
        (($entry['shape'] ?? 'record') !== 'table' ||
          array_diff(array_keys($rule), ['type']) ||
          in_array($key, $entry['fill_down'] ?? [], true))) {
        throw new \LogicException("Invalid ignored field definition for $key.");
      }
    }
    if (($entry['shape'] ?? 'record') === 'table') {
      [[$col_start, $row_start], [$col_end, $row_end]] = $this->tableRangeBoundaries($entry['range']);
      $columns = $col_end - $col_start + 1;
      $offset = 0;
      foreach ($fields as $key => &$rule) {
        if (array_key_exists('value', $rule) || ($rule['type'] ?? null) === 'synthetic') {
          continue;
        }
        // Column offset within the range, used to pick the value out of each row.
        $rule['_col'] = $offset;
        if (!array_key_exists('cell', $rule)) {
          $rule['cell'] = Coordinate::stringFromColumnIndex($col_start + $offset);
        }
        $offset++;
      }
      unset($rule);
      if ($offset !== $columns) {
        throw new \LogicException(sprintf('Range %s has %d columns but %d cell fields are defined.', $entry['range'], $columns, $offset));
      }
    }
    return $fields;
  }

  /**
   * Read a dataset from the worksheet.
   *
   * @return array
   *   Rows, first sheet row, and the resolved range for tables.
   */
  protected function readDataset(Worksheet $sheet, array $entry, array $context): array {
    $rules = $this->fieldRules($entry);

    if (($entry['shape'] ?? 'record') === 'table') {
      $range = $this->resolveTableRange($sheet, $entry['range']);
      [[, $row_start], [, $row_end]] = $this->tableRangeBoundaries($range);
      $values = $sheet->rangeToArrayYieldRows($range, null, true, false, false);
      $rows = [];
      $previous = [];
      foreach ($values as $cells) {
        $row = [];
        foreach ($rules as $key => $rule) {
          if (in_array($rule['type'] ?? null, ['synthetic', 'ignore'], true)) {
            continue;
          }
          $row[$key] = array_key_exists('value', $rule)
            ? $this->interpolate($rule['value'], $context)
            : $this->normalizeValue($cells[$rule['_col']] ?? null);
        }
        foreach ($entry['fill_down'] ?? [] as $key) {
          if (is_null($row[$key]) && array_key_exists($key, $previous)) {
            $row[$key] = $previous[$key];
          }
        }
        $previous = $row;
        $rows[] = $this->calculateSyntheticFields($rules, $row, (int) $row_start + count($rows));
      }
      return ['rows' => $rows, 'first_row' => (int) $row_start, 'range' => $range];
    }

    $row = [];
    foreach ($rules as $key => $rule) {
      if (($rule['type'] ?? null) === 'synthetic') {
        continue;
      }
      if (array_key_exists('value', $rule)) {
        $row[$key] = $this->interpolate($rule['value'], $context);
      }
      else {
        $row[$key] = $this->normalizeValue($sheet->getCell($rule['cell'])->getCalculatedValue());
      }
    }
    return ['rows' => [$this->calculateSyntheticFields($rules, $row)], 'first_row' => null];
  }

  /**
   * Calculate synthetic fields from the complete source row.
   */
  protected function calculateSyntheticFields(array $rules, array $row, ?int $row_number = null): array {
    $values = [];
    foreach ($rules as $key => $rule) {
      if (($rule['type'] ?? null) === 'synthetic') {
        try {
          $value = $this->{$rule['callback']}($row);
          if ((!is_scalar($value) && !is_null($value)) || (is_float($value) && !is_finite($value))) {
            throw new \UnexpectedValueException("Invalid synthetic value for $key.");
          }
        }
        catch (\Throwable $error) {
          $location = $row_number === null ? '' : " on row $row_number";
          throw new \UnexpectedValueException("Unable to calculate $key$location: " . $error->getMessage(), 0, $error);
        }
        $values[$key] = $value;
      }
    }
    return array_merge($row, $values);
  }

  /**
   * Convert "not available" markers to NULL and trim strings.
   */
  protected function normalizeValue($value) {
    if (is_null($value)) {
      return null;
    }
    if (is_string($value)) {
      $value = trim($value);
      if (in_array(strtolower($value), $this->not_available, true)) {
        return null;
      }
    }
    return $value;
  }

  /**
   * Convert the read rows into API payload rows: resolve lookups to keys, strip
   * the # prefix from NOC codes and cast numeric strings to numbers.
   */
  protected function prepareRows(array $entry, array $rows): array {
    $rules = $this->fieldRules($entry);
    $prepared = [];
    foreach ($rows as $row) {
      $out = [];
      foreach ($rules as $key => $rule) {
        if (($rule['type'] ?? null) === 'ignore') {
          continue;
        }
        $value = $row[$key] ?? null;
        $type = $rule['type'] ?? null;
        if (in_array($type, ['industry', 'region'])) {
          $value = $this->resolveLookup($type, $value, $rule) ?? $value;
        }
        elseif ($type === 'noc') {
          // NOC codes stay text so leading zeros survive; drop the sheet's # prefix.
          if (!is_null($value)) {
            $value = $this->nocCode($value);
          }
        }
        elseif (!is_null($type) && is_numeric($value)) {
          $value = $value + 0;
        }
        $out[$key] = $value;
      }
      $prepared[] = $out;
    }
    return $prepared;
  }
}
