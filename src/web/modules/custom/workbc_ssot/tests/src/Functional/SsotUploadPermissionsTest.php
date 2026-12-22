<?php

namespace Drupal\Tests\workbc_ssot\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests SSoT navigation and page access as real logged-in users.
 */
#[Group('workbc_ssot')]
#[RunTestsInSeparateProcesses]
class SsotUploadPermissionsTest extends BrowserTestBase {

  protected static $modules = ['workbc_ssot', 'workbc_custom', 'node', 'file', 'path_alias', 'views', 'block', 'big_pipe', 'mobile_detect'];

  protected $defaultTheme = 'stark';

  protected bool $useOneTimeLoginLinks = FALSE;

  // The existing log view has schema gaps unrelated to permission checks.
  protected static $configSchemaCheckerExclusions = ['views.view.ssot_log'];

  public function installDrupal(): void {
    parent::installDrupal();
    $this->writeSettings([
      'settings' => [
        'file_private_path' => (object) [
          'value' => $this->root . '/' . $this->siteDirectory . '/private',
          'required' => TRUE,
        ],
      ],
      'config' => [
        'workbc' => (object) [
          'value' => [
            'ssot_url' => 'http://127.0.0.1:1',
            'paths' => [
              'career_exploration' => '/explore-careers',
              'career_exploration_search' => '/explore-careers/search',
              'career_trek' => '/career-trek',
            ],
          ],
          'required' => TRUE,
        ],
      ],
    ]);
  }

  protected function setUp(): void {
    parent::setUp();

    // Do not let the authenticated role supply extra permissions.
    $role = Role::load(Role::AUTHENTICATED_ID);
    $role->set('permissions', [])->save();

    $module_path = $this->root . '/' . $this->container->get('extension.list.module')->getPath('workbc_ssot');
    $view = Yaml::parseFile(dirname($module_path, 4) . '/config/sync/views.view.ssot_log.yml');
    unset($view['uuid']);
    View::create($view)->save();

    $this->container->get('router.builder')->rebuild();
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('page_title_block');
  }

  private function openResubmit(int $id): void {
    $this->drupalGet('/admin/config/workbc/ssot/log');
    $link = $this->getSession()->getPage()->find('css', 'a[href*="/log/' . $id . '/resubmit"]');
    $this->assertNotNull($link);
    $this->getSession()->visit($this->baseUrl . $link->getAttribute('href'));
    $this->checkForMetaRefresh();
  }

  public function testSingleSheetPermissions(): void {
    $module_path = $this->container->get('extension.list.module')->getPath('workbc_ssot');
    $sheets = [];
    foreach (glob("$module_path/src/Form/SsotUpload*Form.php") as $file) {
      $class = 'Drupal\\workbc_ssot\\Form\\' . basename($file, '.php');
      $id = $class::getUploadId();
      $sheets[$id] = [
        'path' => '/admin/config/workbc/ssot/upload/' . str_replace('_', '-', $id),
        'title' => $class::getUploadTitle(),
      ];
    }
    $this->assertNotEmpty($sheets);

    foreach ($sheets as $id => $sheet) {
      $permission = 'upload ssot datasheet ' . $id;
      $user = $this->drupalCreateUser([$permission]);
      $granted = [];
      foreach (Role::loadMultiple($user->getRoles()) as $role) {
        $granted = array_merge($granted, $role->getPermissions());
      }
      $this->assertEqualsCanonicalizing([$permission], array_unique($granted));
      $this->drupalLogin($user);

      $this->drupalGet('/admin/config/workbc/ssot/upload');
      $this->assertSession()->statusCodeEquals(200);
      foreach ($sheets as $other_id => $other_sheet) {
        if ($id === $other_id) {
          $this->assertSession()->linkExists($other_sheet['title']);
        }
        else {
          $this->assertSession()->linkNotExists($other_sheet['title']);
        }
      }
      $this->assertSession()->linkNotExists('Upload Log');
      $this->assertSession()->linkNotExists('Refresh Datasets');
      $this->clickLink($sheet['title']);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementTextContains('css', 'h1', $sheet['title']);
      $this->assertSession()->fieldExists('Year');
      $this->assertSession()->buttonExists('Submit');

      foreach ($sheets as $other_id => $other_sheet) {
        $this->drupalGet($other_sheet['path']);
        $this->assertSession()->statusCodeEquals($id === $other_id ? 200 : 403);
      }
      foreach (['/admin/config/workbc/ssot/log', '/admin/config/workbc/ssot/refresh', '/admin/config/workbc'] as $path) {
        $this->drupalGet($path);
        $this->assertSession()->statusCodeEquals(403);
      }
      $this->drupalLogout();
    }
  }

  public function testNoUploadPermission(): void {
    $this->drupalLogin($this->drupalCreateUser([]));
    foreach ([
      '/admin/config/workbc/ssot/upload',
      '/admin/config/workbc/ssot/upload/monthly-labour-market-updates',
      '/admin/config/workbc/ssot/upload/industry-outlook',
      '/admin/config/workbc/ssot/upload/labour-force-survey',
      '/admin/config/workbc/ssot/log',
      '/admin/config/workbc/ssot/refresh',
    ] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
  }

  public function testAdministratorPermission(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer ssot settings']));
    $this->drupalGet('/admin/config/workbc/ssot/upload');
    $this->assertSession()->statusCodeEquals(200);
    foreach (['Labour Market Monthly Update', 'B.C. Labour Market Outlook: Industry Profile', 'Labour Force Survey', 'Upload Log', 'Refresh Datasets'] as $title) {
      $this->assertSession()->linkExists($title);
    }
    foreach ([
      '/admin/config/workbc/ssot/upload/monthly-labour-market-updates',
      '/admin/config/workbc/ssot/upload/industry-outlook',
      '/admin/config/workbc/ssot/upload/labour-force-survey',
      '/admin/config/workbc/ssot/log',
      '/admin/config/workbc/ssot/refresh',
    ] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  public function testTableValidationRowsInLog(): void {
    $account = $this->drupalCreateUser(['administer ssot settings']);
    $this->drupalLogin($account);
    $id = $this->container->get('database')->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'industry_outlook',
      'validation_results' => json_encode([
        'version' => 1,
        'datasets' => ['example' => [
          ['row' => 3, 'result' => 'success', 'message' => 'Passed'],
          ['row' => 4, 'result' => 'warning', 'message' => 'Warning'],
          ['row' => 5, 'result' => 'warning', 'message' => 'Review'],
          ['row' => 5, 'result' => 'error', 'message' => 'Error'],
          ['result' => 'error', 'message' => '❌ <strong>noc</strong>: <em>Missing NOCs.</em> Add them.', 'scope' => 'aggregate'],
        ]],
        'table_rows' => ['example' => ['first_row' => 3, 'count' => 4]],
        'validation_counts' => ['example' => 5],
      ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    ])->execute();

    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id);
    $this->assertSession()->statusCodeEquals(200);
    $aggregate = '//details[contains(@class, "ssot-validation-results-error")]//details[contains(@class, "ssot-validation-results-aggregate")]';
    $this->assertSession()->elementExists('xpath', $aggregate . '/summary[contains(., "Aggregate validation")]');
    $this->assertSession()->elementExists('xpath', $aggregate . '//li[strong[text()="noc"] and em[text()="Missing NOCs."] and contains(., "Add them.")]');
    $this->assertSession()->elementExists('xpath', $aggregate . '/following::details[contains(@class, "ssot-validation-results-row")]');
    foreach (['success' => '✅ Row 3', 'warning' => '⚠️ Row 4', 'error' => '❌ Row 5'] as $status => $title) {
      $this->assertSession()->elementExists('xpath', '//details[contains(@class, "ssot-validation-results-' . $status . '")]//details[contains(@class, "ssot-validation-results-row")]/summary[contains(., "' . $title . '")]');
    }
    $this->assertSession()->elementNotExists('xpath', '//details[summary[contains(., "❌ Row 5")]]//li');
    $this->assertSession()->elementExists('xpath', '//details[summary[contains(., "✅ Row 6")]][not(@open)]');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/validation/example/row/5');
    $this->assertSession()->pageTextContains('Review');
    $this->assertSession()->pageTextContains('Error');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/validation/example/row/6');
    $this->assertSession()->pageTextContains('No validations were applied to this row.');
  }

  public function testProgressiveValidationAccessAndPaging(): void {
    $owner = $this->drupalCreateUser(['upload ssot datasheet skills']);
    $other = $this->drupalCreateUser(['upload ssot datasheet skills']);
    $snapshot = [
      'version' => 1,
      'datasets' => ['skills' => [
        ['row' => 2, 'result' => 'warning', 'message' => '<strong>Warning</strong><script>alert(1)</script>'],
      ]],
      'table_rows' => ['skills' => ['first_row' => 2, 'count' => 120]],
    ];
    $id = $this->container->get('database')->insert('workbc_ssot_log')->fields([
      'uid' => $owner->id(),
      'dataset_name' => 'skills',
      'validation_results' => json_encode($snapshot, JSON_THROW_ON_ERROR),
    ])->execute();
    $base = '/admin/config/workbc/ssot/log/' . $id . '/validation/skills';
    $this->drupalGet($base . '/row/2');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($other);
    $this->drupalGet($base . '/row/2');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($owner);
    $this->drupalGet($base . '/success/0');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertCount(50, $this->getSession()->getPage()->findAll('css', 'details[data-validation-row]'));
    $this->assertSession()->pageTextContains('Rows 1-50 of 119');
    $this->assertSession()->linkNotExists('Previous rows');
    $this->clickLink('Next rows');
    $this->assertSession()->pageTextContains('Rows 51-100 of 119');
    $this->clickLink('Next rows');
    $this->assertCount(19, $this->getSession()->getPage()->findAll('css', 'details[data-validation-row]'));
    $this->assertSession()->linkNotExists('Next rows');
    $this->drupalGet($base . '/row/2', ['query' => ['ajax' => 1]]);
    $this->assertSession()->statusCodeEquals(200);
    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertStringContainsString('<strong>Warning</strong>', $data['html']);
    $this->assertStringNotContainsString('<script>', $data['html']);
    $this->assertStringContainsString('no-store', $this->getSession()->getResponseHeader('Cache-Control'));
    foreach (['/row/122', '/success/3', '/error/-1'] as $suffix) {
      $this->drupalGet($base . $suffix);
      $this->assertSession()->statusCodeEquals(404);
    }
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/validation/missing/success/0');
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id);
    $this->assertSession()->statusCodeEquals(403);
    foreach (Role::loadMultiple($owner->getRoles()) as $role) {
      $role->revokePermission('upload ssot datasheet skills')->save();
    }
    $this->drupalGet($base . '/row/2');
    $this->assertSession()->statusCodeEquals(403);
  }

  public function testValidationAttemptsAndLogView(): void {
    $account = $this->drupalCreateUser(['administer ssot settings']);
    $this->drupalLogin($account);
    $this->drupalGet('/admin/config/workbc/ssot/upload/high-opportunity-occupations');
    $this->submitForm([], 'Submit');
    $entries = $this->container->get('database')->select('workbc_ssot_log', 'l')
      ->fields('l')->execute()->fetchAll();
    $this->assertCount(1, $entries);
    $this->assertSame('failure', $entries[0]->valid);
    $this->assertEquals(0, $entries[0]->file_id);
    $this->assertEquals(0, $entries[0]->submitted);
    $snapshot = json_decode($entries[0]->validation_results, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertNotEmpty($snapshot['errors']);
    $this->assertSession()->addressEquals('/admin/config/workbc/ssot/upload/high-opportunity-occupations');
    $this->assertSession()->fieldExists('Year');
    $this->assertSession()->pageTextNotContains('Validation results');

    $database = $this->container->get('database');
    foreach (['success', 'overridden', NULL] as $status) {
      $ids[$status ?? 'unknown'] = $database->insert('workbc_ssot_log')->fields([
        'timestamp' => time(),
        'uid' => $account->id(),
        'dataset_name' => 'industry_outlook',
        'notes' => $status ?? 'historical',
        'valid' => $status,
        'validation_results' => $status === 'success' ? json_encode([
          'version' => 1,
          'datasets' => ['example' => [
            ['result' => 'success', 'message' => '✅ <strong>Passed</strong> <script>alert(1)</script>'],
            ['result' => 'warning', 'message' => 'Warning result'],
            ['result' => 'error', 'message' => 'Error result'],
          ]],
          'errors' => ['Example form error'],
          'validation_counts' => ['example' => 5],
        ], JSON_THROW_ON_ERROR) : NULL,
        'submitted' => 1,
      ])->execute();
    }
    $retired_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => '<b>retired_sheet</b>',
      'notes' => 'Retired sheet',
    ])->execute();

    $this->drupalGet('/admin/config/workbc/ssot/log');
    $this->assertSession()->statusCodeEquals(200);
    $cells = $this->getSession()->getPage()->findAll('css', 'td.views-field-dataset-name');
    $datasheets = array_map(static fn($cell) => trim($cell->getText()), $cells);
    $this->assertContains('High Opportunity Occupations', $datasheets);
    $this->assertContains('B.C. Labour Market Outlook: Industry Profile', $datasheets);
    $this->assertContains('<b>retired_sheet</b>', $datasheets);
    $this->assertSession()->responseNotContains('<b>retired_sheet</b>');
    foreach (['Valid?', 'Operations', 'Validation failed.', 'Validation passed without errors.', 'Validation errors were overridden.', 'Validation result is unavailable.'] as $text) {
      $this->assertSession()->responseContains($text);
    }
    $this->assertSession()->responseContains('/log/' . $entries[0]->oid);
    $this->assertSession()->responseContains('/log/' . $entries[0]->oid . '/resubmit');
    $this->assertSession()->responseNotContains('/log/' . $retired_id . '/resubmit');
    $this->drupalGet('/admin/config/workbc/ssot/log', ['query' => ['valid' => 'unknown']]);
    $this->assertSession()->responseContains('historical');
    $this->assertSession()->responseNotContains('Validation failed.');
    $this->assertSession()->responseNotContains('Validation passed without errors.');
    $this->drupalGet('/admin/config/workbc/ssot/log', ['query' => ['valid' => 'success']]);
    $this->assertSession()->responseContains('Validation passed without errors.');
    $this->assertSession()->responseNotContains('Validation failed.');
    $this->assertSession()->responseNotContains('historical');
    $this->drupalGet('/admin/config/workbc/ssot/log', ['query' => ['dataset' => 'high_opportunity_occupations']]);
    $this->assertSession()->responseContains('Validation failed.');
    $this->assertSession()->responseNotContains('historical');

    $this->drupalGet('/admin/config/workbc/ssot/log/' . $entries[0]->oid);
    $this->assertSession()->statusCodeEquals(200);
    $link = $this->assertSession()->elementExists('xpath', '//table//tr[td[1][normalize-space(.) = "Who"]]//a[@href="/user/' . $account->id() . '"]');
    $this->assertSame($account->getDisplayName(), $link->getText());
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Datasheet"]]/td[2]', 'High Opportunity Occupations');
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Valid?"]]/td[2]', '❌ Validation failed.');
    $this->assertSession()->pageTextContains('Validation results');
    $this->assertSession()->pageTextContains('Form errors');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $ids['success']);
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Datasheet"]]/td[2]', 'B.C. Labour Market Outlook: Industry Profile');
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Valid?"]]/td[2]', '✅ Validation passed without errors.');
    $this->assertSession()->responseContains('<strong>Passed</strong>');
    $this->assertSession()->responseNotContains('<script>alert(1)</script>');
    $this->assertSession()->elementExists('xpath', '//h2[normalize-space(.) = "Validation results"]/parent::div');
    $this->assertSession()->elementExists('xpath', '//h2[normalize-space(.) = "Validation results"]/following-sibling::details[1]/summary[contains(., "Form errors")]');
    $this->assertSession()->elementExists('xpath', '//details[summary[contains(., "example: 1 errors, 1 warnings out of 5 validations")]]/details[1]/summary[contains(., "Errors")]');
    $this->assertSession()->elementExists('xpath', '//details[summary[contains(., "example: 1 errors, 1 warnings out of 5 validations")]]/details[2]/summary[contains(., "Warnings")]');
    $this->assertCount(3, $this->getSession()->getPage()->findAll('css', '.ssot-validation-results-dataset ul'));
    $this->assertSession()->responseContains('extra.admin.css');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $ids['overridden']);
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Valid?"]]/td[2]', '⚠️ Validation errors were overridden.');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $ids['unknown']);
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Valid?"]]/td[2]', '❓ Validation result is unavailable.');
    $this->assertSession()->pageTextContains('Validation results were not recorded');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $retired_id);
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Datasheet"]]/td[2]', '<b>retired_sheet</b>');
    $this->assertSession()->responseNotContains('<b>retired_sheet</b>');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $entries[0]->oid . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $retired_id . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
  }

  #[DataProvider('validationModeProvider')]
  public function testResubmitInvalidAndIgnoreErrors(bool $batch = TRUE): void {
    if (!$batch) {
      $settings = $this->siteDirectory . '/settings.php';
      chmod($settings, 0666);
      file_put_contents($settings, "\ndefine('WORKBC_SSOT_BATCH_VALIDATION', FALSE);\n", FILE_APPEND);
    }
    $account = $this->drupalCreateUser(['administer ssot settings']);
    $directory = 'private://ssot';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Sheet 1');
    $sheet->setCellValue('A2', 'Example');
    $sheet->setCellValue('B2', -1);
    (new Xlsx($spreadsheet))->save('private://ssot/invalid-rules.xlsx');
    $file = File::create(['uri' => 'private://ssot/invalid-rules.xlsx', 'uid' => $account->id()]);
    $file->setPermanent();
    $file->save();
    $database = $this->container->get('database');
    $id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => mktime(0, 0, 0, 1, 1, (int) date('Y')),
      'file_id' => $file->id(),
      'file_timestamp' => intdiv(time() - 3600, 60) * 60,
      'valid' => 'failure',
      'override_errors' => 0,
    ])->execute();
    $this->container->get('file.usage')->add($file, 'workbc_ssot', 'upload_log', $id);
    $missing_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'valid' => 'failure',
      'notes' => 'Missing file',
    ])->execute();
    file_put_contents('private://ssot/corrupt.xlsx', 'not a spreadsheet');
    $corrupt_file = File::create(['uri' => 'private://ssot/corrupt.xlsx', 'uid' => $account->id()]);
    $corrupt_file->setPermanent();
    $corrupt_file->save();
    $corrupt_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => mktime(0, 0, 0, 1, 1, (int) date('Y')),
      'file_id' => $corrupt_file->id(),
      'file_timestamp' => intdiv(time() - 3600, 60) * 60,
      'valid' => 'failure',
    ])->execute();
    $this->container->get('file.usage')->add($corrupt_file, 'workbc_ssot', 'upload_log', $corrupt_id);

    $this->drupalLogin($account);
    $this->drupalGet('/admin/config/workbc/ssot/log');
    $link = $this->getSession()->getPage()->find('css', 'a[href*="/log/' . $id . '/resubmit"]');
    $this->assertNotNull($link);
    $this->assertSame('Resubmit and ignore errors', trim($link->getText()));
    $this->assertStringContainsString('token=', $link->getAttribute('href'));
    $this->getSession()->visit($this->baseUrl . $link->getAttribute('href'));
    $this->assertSame($batch, str_contains($this->getSession()->getCurrentUrl(), '/batch?'));
    $this->checkForMetaRefresh();
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Are you sure');
    $this->assertSession()->pageTextContains('Validation results');
    $attempt = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('overridden', $attempt->valid);
    $this->assertEquals(1, $attempt->override_errors);
    $this->assertEquals(0, $attempt->submitted);
    $snapshot = json_decode($attempt->validation_results, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertContains(TRUE, array_column($snapshot['datasets']['high_opportunity_occupations'], 'overridden'));
    $this->assertNotContains('error', array_column($snapshot['datasets']['high_opportunity_occupations'], 'result'));

    $this->openResubmit($missing_id);
    $this->assertSession()->pageTextContains('The original spreadsheet is unavailable.');
    $this->assertSession()->checkboxChecked('Ignore validation errors');
    $this->assertSession()->fieldValueEquals('notes', 'Missing file');

    $this->openResubmit($corrupt_id);
    $this->assertSession()->pageTextNotContains('Are you sure');
    $this->assertSession()->checkboxChecked('Ignore validation errors');
    $corrupt_attempt = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('failure', $corrupt_attempt->valid);
    $this->assertEquals(1, $corrupt_attempt->override_errors);
    $this->assertNotEmpty(json_decode($corrupt_attempt->validation_results, TRUE, 512, JSON_THROW_ON_ERROR)['errors']);
    $this->submitForm(['year' => (int) date('Y') + 1], 'Submit');
    $retry = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertGreaterThan($corrupt_attempt->oid, $retry->oid);
    $this->assertSame('failure', $retry->valid);

    $this->drupalGet('/admin/config/workbc/ssot/upload/high-opportunity-occupations');
    $this->getSession()->getPage()->attachFileToField('files[source_file]', $this->container->get('file_system')->realpath($file->getFileUri()));
    $this->submitForm([], 'Upload');
    $this->getSession()->getPage()->checkField('Ignore validation errors');
    $this->getSession()->getPage()->pressButton('Submit');
    $this->assertSame($batch, str_contains($this->getSession()->getCurrentUrl(), '/batch?'));
    $this->checkForMetaRefresh();
    $this->assertSession()->pageTextContains('Are you sure');
    $upload = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('overridden', $upload->valid);
    $this->assertSame($snapshot, json_decode($upload->validation_results, TRUE, 512, JSON_THROW_ON_ERROR));
  }

  public static function validationModeProvider(): array {
    return ['batch validation' => [TRUE], 'direct validation' => [FALSE]];
  }

  public function testBackendResubmission(): void {
    $account = $this->drupalCreateUser(['administer ssot settings']);
    $directory = 'private://ssot';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Sheet 1');
    $sheet->setCellValue('A2', 'Example');
    $sheet->setCellValue('B2', 1);
    (new Xlsx($spreadsheet))->save('private://ssot/backend.xlsx');
    $file = File::create(['uri' => 'private://ssot/backend.xlsx', 'uid' => $account->id()]);
    $file->setPermanent();
    $file->save();
    $database = $this->container->get('database');
    $id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => mktime(0, 0, 0, 1, 1, (int) date('Y') - 7),
      'file_id' => $file->id(),
      'file_timestamp' => intdiv(time() - 3600, 60) * 60,
      'notes' => 'Backend resubmission',
      'validation_results' => json_encode([
        'version' => 1,
        'datasets' => ['example' => [['result' => 'success', 'message' => str_repeat('Previous validation. ', 100000)]]],
        'errors' => [],
      ], JSON_THROW_ON_ERROR),
      'valid' => 'overridden',
      'override_errors' => 1,
      'update_repo' => 1,
      'submitted' => 0,
    ])->execute();
    $this->container->get('file.usage')->add($file, 'workbc_ssot', 'upload_log', $id);
    $this->drupalLogin($account);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/resubmit', ['query' => ['token' => 'invalid']]);
    $this->assertSession()->statusCodeEquals(403);
    $this->assertEquals(1, $database->select('workbc_ssot_log', 'l')->countQuery()->execute()->fetchField());
    $this->drupalGet('/admin/config/workbc/ssot/log');
    $link = $this->getSession()->getPage()->find('css', 'a[href*="/log/' . $id . '/resubmit"]');
    $this->assertNotNull($link);
    $url = $link->getAttribute('href');
    $this->assertSame('Resubmit', trim($link->getText()));
    $this->assertStringContainsString('token=', $url);
    $database->update('workbc_ssot_log')->fields(['dataset_name' => 'retired_sheet'])->condition('oid', $id)->execute();
    $this->getSession()->visit($this->baseUrl . $url);
    $this->assertSession()->statusCodeEquals(404);
    $this->assertEquals(1, $database->select('workbc_ssot_log', 'l')->countQuery()->execute()->fetchField());
    $database->update('workbc_ssot_log')->fields(['dataset_name' => 'high_opportunity_occupations'])->condition('oid', $id)->execute();
    $this->getSession()->visit($this->baseUrl . $url);
    $this->assertSession()->pageTextContains('Validating High Opportunity Occupations');
    $this->assertSession()->elementExists('css', '.progress__bar');
    $pending = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertNull($pending->valid);
    $this->assertNull($pending->validation_results);
    $this->assertEquals(0, $pending->submitted);
    $store = $this->container->get('keyvalue.expirable')->get('tempstore.private.workbc_ssot_validation');
    $jobs = array_values($store->getAll());
    $this->assertCount(1, $jobs);
    $this->assertLessThan(8192, strlen(serialize($jobs[0]->data)));
    $this->assertObjectNotHasProperty('validation_results', $jobs[0]->data['storage']['resubmit_entry']);
    $this->checkForMetaRefresh();
    $this->assertSame(200, $this->getSession()->getStatusCode(), $this->getSession()->getCurrentUrl());
    $this->assertSession()->pageTextContains('Are you sure');
    $this->assertSession()->pageTextContains('Validation results');
    $this->assertSession()->responseNotContains('data-ssot-resubmit');
    // Outside production and test the repository update is always off by default.
    $this->assertSession()->checkboxNotChecked('Update SSoT repo');
    $this->assertSession()->pageTextContains('high_opportunity_occupations: 0 errors,');
    $this->assertSession()->pageTextNotContains('high_opportunity_occupations: 0 errors, 0 warnings');
    $entries = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid')->execute()->fetchAll();
    $this->assertCount(2, $entries);
    $this->assertEquals($pending->oid, $entries[1]->oid);
    $this->assertSame('overridden', $entries[1]->valid);
    $this->assertSession()->elementExists('css', 'a.ssot-validation-load-row[href*="/log/' . $entries[1]->oid . '/validation/high_opportunity_occupations/row/2"]');
    $this->assertEquals(0, $entries[1]->submitted);
    $this->assertEquals($entries[0]->file_timestamp, $entries[1]->file_timestamp);
    $this->assertEquals($entries[0]->dataset_period, $entries[1]->dataset_period);
    $this->assertEquals($entries[0]->file_id, $entries[1]->file_id);
    $this->assertSame('Backend resubmission', $entries[1]->notes);
    $this->assertNull($entries[1]->update_repo);
    $confirmation_url = $this->getSession()->getCurrentUrl();
    $jobs = array_values($store->getAll());
    $this->assertCount(1, $jobs);
    $this->assertObjectNotHasProperty('validation_results', $jobs[0]->data['storage']['resubmit_entry']);
    $other = $this->drupalCreateUser(['administer ssot settings']);
    $this->drupalLogout();
    $this->drupalLogin($other);
    $this->getSession()->visit($confirmation_url);
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalLogout();
    $this->drupalLogin($account);
    $this->getSession()->visit($confirmation_url);
    $this->assertSession()->pageTextContains('Are you sure');
    $this->submitForm([], 'Confirm');
    $this->assertSession()->addressEquals('/admin/config/workbc/ssot/upload/high-opportunity-occupations');
    $this->assertSession()->pageTextContains('could not be verified');
    $this->assertSession()->pageTextContains('Do not resubmit until an administrator has checked');
    $this->assertSession()->pageTextNotContains('Are you sure');
    $this->getSession()->visit($confirmation_url);
    $this->assertSession()->statusCodeEquals(404);
  }

  public function testResubmissionRevalidatesWithoutWriting(): void {
    $this->config('file.settings')->set('make_unused_managed_files_temporary', TRUE)->save();
    $owner = $this->drupalCreateUser([]);
    $administrator = $this->drupalCreateUser(['administer ssot settings']);
    $directory = 'private://ssot';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Sheet 1');
    $sheet->setCellValue('A2', 'Example');
    $sheet->setCellValue('B2', 1);
    (new Xlsx($spreadsheet))->save('private://ssot/test.xlsx');
    $file = File::create(['uri' => 'private://ssot/test.xlsx', 'uid' => $owner->id()]);
    $file->setPermanent();
    $file->save();
    $database = $this->container->get('database');
    $id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $owner->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => mktime(0, 0, 0, 1, 1, (int) date('Y') - 7),
      'file_id' => $file->id(),
      'file_timestamp' => intdiv(time() - 3600, 60) * 60,
      'notes' => 'Original notes',
      'valid' => 'overridden',
      'override_errors' => 1,
      'update_repo' => 0,
      'submitted' => 1,
      'latest' => 1,
    ])->execute();
    $usage = $this->container->get('file.usage');
    $this->assertEmpty($usage->listUsage($file));
    $this->container->get('module_handler')->loadInclude('workbc_ssot', 'install');
    $sandbox = [];
    workbc_ssot_update_11003($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
    $this->assertEquals(1, $usage->listUsage($file)['workbc_ssot']['upload_log'][$id]);
    $sandbox = [];
    workbc_ssot_update_11003($sandbox);
    $this->assertEquals(1, $usage->listUsage($file)['workbc_ssot']['upload_log'][$id]);

    $this->drupalLogin($administrator);
    $this->openResubmit($id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Validation results');
    $this->assertSession()->pageTextContains('Are you sure');
    $entries = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid')->execute()->fetchAll();
    $this->assertCount(2, $entries);
    $this->assertSame('overridden', $entries[1]->valid);
    $this->assertEquals(0, $entries[1]->submitted);
    $this->assertEquals($entries[0]->file_timestamp, $entries[1]->file_timestamp);
    $this->assertEquals(1, $entries[0]->latest);
    $usage = $this->container->get('file.usage')->listUsage($file);
    $this->assertArrayHasKey($entries[1]->oid, $usage['workbc_ssot']['upload_log']);

    $failure_source_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $owner->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => $entries[0]->dataset_period,
      'file_id' => $file->id(),
      'file_timestamp' => $entries[0]->file_timestamp,
      'valid' => 'success',
      'override_errors' => 0,
      'update_repo' => 0,
    ])->execute();
    $this->openResubmit($failure_source_id);
    $this->assertSession()->pageTextContains('Validation results');
    $this->assertSession()->pageTextContains('Please re-upload the sheet once the errors have been corrected.');
    $this->assertSession()->pageTextNotContains('Are you sure');
    $this->assertSession()->buttonNotExists('Submit');
    $this->assertSession()->buttonExists('Cancel');
    $this->assertSession()->fieldNotExists('Update SSoT repo');
    $this->assertSession()->elementExists('xpath', '//details[summary[contains(., "high_opportunity_occupations:")]]/details[1]/summary[contains(., "Errors")]');
    $failed = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('failure', $failed->valid);
    $this->assertEquals(0, $failed->submitted);
    $snapshot = json_decode($failed->validation_results, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertGreaterThanOrEqual(count($snapshot['datasets']['high_opportunity_occupations']), $snapshot['validation_counts']['high_opportunity_occupations']);
    $results_url = $this->getSession()->getCurrentUrl();
    $this->submitForm([], 'Cancel');
    $this->assertSession()->addressEquals('/admin/config/workbc/ssot/upload/high-opportunity-occupations');
    $this->assertSession()->fieldExists('Year');
    $this->assertSession()->fieldNotExists('Update SSoT repo');
    $this->getSession()->visit($results_url);
    $this->assertSession()->statusCodeEquals(404);

    $invalid_path = $this->container->get('file_system')->realpath('public://') . '/invalid.xlsx';
    file_put_contents($invalid_path, 'not a spreadsheet');
    $this->drupalGet('/admin/config/workbc/ssot/upload/high-opportunity-occupations');
    $this->getSession()->getPage()->attachFileToField('files[source_file]', $invalid_path);
    $this->submitForm([], 'Upload');
    $this->assertEquals(4, $database->select('workbc_ssot_log', 'l')->countQuery()->execute()->fetchField());
    $this->submitForm([], 'Submit');
    $invalid = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('failure', $invalid->valid);
    $this->assertNotEmpty($invalid->file_id);
    $this->assertTrue(File::load($invalid->file_id)->isPermanent());
    $this->assertNotEmpty(json_decode($invalid->validation_results, TRUE, 512, JSON_THROW_ON_ERROR)['errors']);

    $success_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $owner->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => $entries[0]->dataset_period,
      'file_id' => $file->id(),
      'file_timestamp' => $entries[0]->file_timestamp,
      'notes' => 'Unsubmitted success',
      'valid' => 'success',
      'override_errors' => 1,
      'update_repo' => 0,
      'submitted' => 0,
    ])->execute();
    $this->container->get('file.usage')->add($file, 'workbc_ssot', 'upload_log', $success_id);
    $historical_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $owner->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => $entries[0]->dataset_period,
      'file_id' => $file->id(),
      'file_timestamp' => $entries[0]->file_timestamp,
      'submitted' => 1,
    ])->execute();
    $unknown_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $owner->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'submitted' => 0,
    ])->execute();
    $failed_submitted_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $owner->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'valid' => 'failure',
      'submitted' => 1,
    ])->execute();
    $this->drupalGet('/admin/config/workbc/ssot/log');
    $this->assertSession()->responseContains('/log/' . $success_id . '/resubmit');
    $this->assertSession()->responseContains('/log/' . $entries[1]->oid . '/resubmit');
    $this->assertSession()->responseContains('/log/' . $historical_id . '/resubmit');
    $this->assertSession()->responseContains('/log/' . $failed->oid . '/resubmit');
    $this->assertSession()->responseNotContains('/log/' . $unknown_id . '/resubmit');
    $this->assertSession()->responseContains('/log/' . $failed_submitted_id . '/resubmit');
    $this->openResubmit($success_id);
    $this->assertSession()->pageTextContains('Are you sure');
    $this->assertEquals(1, $database->select('workbc_ssot_log', 'l')->fields('l', ['latest'])->condition('oid', $id)->execute()->fetchField());

    $this->drupalGet('/admin/config/workbc/ssot/log/' . $failed->oid . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/admin/config/workbc/ssot/upload/high-opportunity-occupations', ['query' => ['ssot_resubmit' => $failed->oid]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('Year');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $failed_submitted_id . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $unknown_id . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
    $this->openResubmit($historical_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Validation results');
    $this->openResubmit($entries[1]->oid);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Are you sure');

    $missing_values_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $owner->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'file_id' => $file->id(),
      'notes' => 'Missing period and timestamp',
      'valid' => 'success',
    ])->execute();
    $this->openResubmit($missing_values_id);
    $this->assertSession()->pageTextContains('The original period or spreadsheet timestamp is unavailable or invalid.');
    $this->assertSession()->fieldValueEquals('year', date('Y'));
    $this->assertSession()->responseNotContains('data-ssot-resubmit');

    $this->drupalLogout();
    $this->drupalLogin($owner);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
  }

  public function testResubmissionWithCorruptWorkbook(): void {
    $account = $this->drupalCreateUser(['administer ssot settings']);
    $directory = 'private://ssot';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents('private://ssot/corrupt.xlsx', 'not a spreadsheet');
    $file = File::create(['uri' => 'private://ssot/corrupt.xlsx', 'uid' => $account->id()]);
    $file->setPermanent();
    $file->save();
    $database = $this->container->get('database');
    $id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'dataset_period' => mktime(0, 0, 0, 1, 1, (int) date('Y')),
      'file_id' => $file->id(),
      'file_timestamp' => intdiv(time() - 3600, 60) * 60,
      'notes' => 'Corrupt retained workbook',
      'valid' => 'success',
    ])->execute();
    $this->container->get('file.usage')->add($file, 'workbc_ssot', 'upload_log', $id);
    $this->drupalLogin($account);
    $this->openResubmit($id);
    $this->assertSession()->pageTextContains('Tab "Sheet 1" is not found.');
    $this->assertSession()->fieldValueEquals('notes', 'Corrupt retained workbook');
    $this->assertSession()->fieldExists('Year');
    $attempt = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('failure', $attempt->valid);
    $this->assertEquals(0, $attempt->submitted);
  }

  public function testResubmissionWithoutOriginalFile(): void {
    $account = $this->drupalCreateUser(['administer ssot settings']);
    $database = $this->container->get('database');
    $id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'high_opportunity_occupations',
      'notes' => 'Missing original file',
      'valid' => 'success',
    ])->execute();
    $retired_id = $database->insert('workbc_ssot_log')->fields([
      'timestamp' => time(),
      'uid' => $account->id(),
      'dataset_name' => 'retired_sheet',
    ])->execute();
    $this->drupalLogin($account);
    $this->drupalGet('/admin/config/workbc/ssot/log');
    $this->assertSession()->responseContains('/log/' . $id . '/resubmit');
    $this->assertSession()->responseNotContains('/log/' . $retired_id . '/resubmit');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $retired_id . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
    $this->openResubmit($id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('The original spreadsheet is unavailable.');
    $this->assertSession()->pageTextContains('The original period or spreadsheet timestamp is unavailable or invalid.');
    $this->assertSession()->fieldValueEquals('year', date('Y'));
    $this->assertSession()->fieldValueEquals('notes', 'Missing original file');
    $this->assertSession()->responseNotContains('data-ssot-resubmit');

    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Sheet 1');
    $sheet->setCellValue('A2', 'Example');
    $sheet->setCellValue('B2', 1);
    $path = $this->container->get('file_system')->realpath('public://') . '/replacement.xlsx';
    (new Xlsx($spreadsheet))->save($path);
    $this->getSession()->getPage()->attachFileToField('files[source_file]', $path);
    $this->submitForm([], 'Upload');
    $this->submitForm([], 'Submit');
    $this->assertSession()->pageTextContains('Validation results');
    $this->assertSession()->pageTextNotContains('Are you sure');
    $entry = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('failure', $entry->valid);
    $this->assertNotEmpty($entry->file_id);
    $this->assertEquals(0, $entry->submitted);
    $this->assertSession()->buttonExists('Cancel');
    $this->submitForm([], 'Cancel');
    $this->assertSession()->addressEquals('/admin/config/workbc/ssot/upload/high-opportunity-occupations');
    $this->assertSession()->fieldExists('Year');

    $missing = File::create(['uri' => 'private://ssot/missing.xlsx', 'uid' => $account->id()]);
    $missing->setPermanent();
    $missing->save();
    $database->update('workbc_ssot_log')->fields([
      'file_id' => $missing->id(),
      'dataset_period' => $entry->dataset_period,
      'file_timestamp' => $entry->file_timestamp,
    ])->condition('oid', $id)->execute();
    $this->openResubmit($id);
    $this->assertSession()->pageTextContains('The original spreadsheet is unavailable.');
    $this->assertSession()->responseNotContains('data-ssot-resubmit');

    $database->update('workbc_ssot_log')->fields([
      'file_id' => $entry->file_id,
      'file_timestamp' => time() + 86400,
    ])->condition('oid', $id)->execute();
    $this->openResubmit($id);
    $this->assertSession()->pageTextContains('The original period or spreadsheet timestamp is unavailable or invalid.');
    $this->assertSession()->responseNotContains('data-ssot-resubmit');
  }

  public function testHistoricalSchemaUpdate(): void {
    $database = $this->container->get('database');
    $schema = $database->schema();
    foreach (['valid', 'validation_results', 'submitted', 'override_errors', 'update_repo'] as $name) {
      $schema->dropField('workbc_ssot_log', $name);
    }
    $id = $database->insert('workbc_ssot_log')->fields([
      'dataset_name' => 'monthly_labour_market_updates',
      'notes' => 'Historical',
      'latest' => 1,
    ])->execute();
    $this->container->get('module_handler')->loadInclude('workbc_ssot', 'install');
    workbc_ssot_update_11002();
    $entry = $database->select('workbc_ssot_log', 'l')->fields('l')->condition('oid', $id)->execute()->fetchObject();
    $this->assertEquals(1, $entry->submitted);
    $this->assertEquals(1, $entry->latest);
    $this->assertNull($entry->valid);
    $this->assertNull($entry->validation_results);
    $this->assertNull($entry->update_repo);
    $new_id = $database->insert('workbc_ssot_log')->fields([
      'dataset_name' => 'monthly_labour_market_updates',
      'notes' => 'Unsubmitted',
      'valid' => 'failure',
    ])->execute();
    workbc_ssot_update_11002();
    $submitted = $database->select('workbc_ssot_log', 'l')->fields('l', ['submitted'])
      ->condition('oid', $new_id)->execute()->fetchField();
    $this->assertEquals(0, $submitted);

    $sandbox = [];
    workbc_ssot_update_11003($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
    file_put_contents('public://history.xlsx', 'historical');
    $file = File::create(['uri' => 'public://history.xlsx']);
    $file->setPermanent();
    $file->save();
    $insert = $database->insert('workbc_ssot_log')->fields(['dataset_name', 'notes', 'file_id']);
    for ($i = 0; $i < 101; $i++) {
      $insert->values(['monthly_labour_market_updates', 'Historical file', $file->id()]);
    }
    $insert->execute();
    $sandbox = [];
    workbc_ssot_update_11003($sandbox);
    $this->assertLessThan(1, $sandbox['#finished']);
    workbc_ssot_update_11003($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
    $references = $this->container->get('file.usage')->listUsage($file)['workbc_ssot']['upload_log'];
    $this->assertCount(101, $references);
    $this->assertSame([1], array_values(array_unique(array_map('intval', $references))));
  }

}
