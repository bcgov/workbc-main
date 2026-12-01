<?php

namespace Drupal\Tests\workbc_ssot\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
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
          'value' => ['paths' => [
            'career_exploration' => '/explore-careers',
            'career_exploration_search' => '/explore-careers/search',
            'career_trek' => '/career-trek',
          ]],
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

  public function testSingleSheetPermissions(): void {
    $module_path = $this->container->get('extension.list.module')->getPath('workbc_ssot');
    $sheets = [];
    foreach (glob("$module_path/src/Form/SsotUpload*Form.php") as $file) {
      $class = 'Drupal\\workbc_ssot\\Form\\' . basename($file, '.php');
      $id = $class::getUploadId();
      $sheets[$id] = [
        'path' => '/admin/config/workbc/ssot/' . str_replace('_', '-', $id),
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
      '/admin/config/workbc/ssot/monthly-labour-market-updates',
      '/admin/config/workbc/ssot/industry-outlook',
      '/admin/config/workbc/ssot/labour-force-survey',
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
      '/admin/config/workbc/ssot/monthly-labour-market-updates',
      '/admin/config/workbc/ssot/industry-outlook',
      '/admin/config/workbc/ssot/labour-force-survey',
      '/admin/config/workbc/ssot/log',
      '/admin/config/workbc/ssot/refresh',
    ] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  public function testValidationAttemptsAndLogView(): void {
    $account = $this->drupalCreateUser(['administer ssot settings']);
    $this->drupalLogin($account);
    $this->drupalGet('/admin/config/workbc/ssot/high-opportunity-occupations');
    $this->submitForm([], 'Submit');
    $entries = $this->container->get('database')->select('workbc_ssot_log', 'l')
      ->fields('l')->execute()->fetchAll();
    $this->assertCount(1, $entries);
    $this->assertSame('failure', $entries[0]->valid);
    $this->assertEquals(0, $entries[0]->file_id);
    $this->assertEquals(0, $entries[0]->submitted);
    $snapshot = json_decode($entries[0]->validation_results, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertNotEmpty($snapshot['errors']);
    $this->assertSession()->addressEquals('/admin/config/workbc/ssot/high-opportunity-occupations');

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
          'datasets' => ['example' => [['result' => 'success', 'message' => '✅ <strong>Passed</strong> <script>alert(1)</script>']]],
          'errors' => [],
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
    $this->assertSession()->responseNotContains('/log/' . $entries[0]->oid . '/resubmit');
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
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $ids['overridden']);
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Valid?"]]/td[2]', '❗ Validation errors were overridden.');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $ids['unknown']);
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Valid?"]]/td[2]', '? Validation result is unavailable.');
    $this->assertSession()->pageTextContains('Validation results were not recorded');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $retired_id);
    $this->assertSession()->elementTextContains('xpath', '//tr[td[1][normalize-space(.) = "Datasheet"]]/td[2]', '<b>retired_sheet</b>');
    $this->assertSession()->responseNotContains('<b>retired_sheet</b>');
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $entries[0]->oid . '/resubmit');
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
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/resubmit');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldValueEquals('notes', 'Original notes');
    $this->assertSession()->fieldValueEquals('year', (string) ((int) date('Y') - 7));
    $this->assertSession()->checkboxChecked('warn_only');
    $this->assertSession()->checkboxNotChecked('repo');
    $this->assertSession()->responseContains('data-ssot-resubmit');
    $this->submitForm([], 'Submit');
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

    $invalid_path = $this->container->get('file_system')->realpath('public://') . '/invalid.xlsx';
    file_put_contents($invalid_path, 'not a spreadsheet');
    $this->drupalGet('/admin/config/workbc/ssot/high-opportunity-occupations');
    $this->getSession()->getPage()->attachFileToField('files[source_file]', $invalid_path);
    $this->submitForm([], 'Upload');
    $this->assertEquals(2, $database->select('workbc_ssot_log', 'l')->countQuery()->execute()->fetchField());
    $this->submitForm([], 'Submit');
    $invalid = $database->select('workbc_ssot_log', 'l')->fields('l')->orderBy('oid', 'DESC')->range(0, 1)->execute()->fetchObject();
    $this->assertSame('failure', $invalid->valid);
    $this->assertNotEmpty($invalid->file_id);
    $this->assertTrue(File::load($invalid->file_id)->isPermanent());
    $this->assertNotEmpty(json_decode($invalid->validation_results, TRUE, 512, JSON_THROW_ON_ERROR)['errors']);

    $this->drupalLogout();
    $this->drupalLogin($owner);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/admin/config/workbc/ssot/log/' . $id . '/resubmit');
    $this->assertSession()->statusCodeEquals(403);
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
