<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\Access\PermissionAccessCheck;
use Drupal\user\PermissionHandlerInterface;
use Drupal\workbc_ssot\Form\SsotUploadFormBase;
use Drupal\workbc_ssot\Form\SsotUploadLmmuForm;
use Drupal\workbc_ssot\Routing\SsotUploadAccess;
use Drupal\workbc_ssot\SsotUploadForms;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Routing\Route;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests upload permissions, route declarations, and navigation.
 */
#[Group('workbc_ssot')]
class SsotUploadAccessTest extends SsotUploadTestBase {

  protected function setUp(): void {
    parent::setUp();
    $container = \Drupal::getContainer();
    $container->set('cache_contexts_manager', new CacheContextsManager($container, ['user.permissions']));
  }

  private function modulePath(): string {
    return dirname(__DIR__, 3);
  }

  private function account(array $permissions): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturnCallback(
      static fn(string $permission): bool => in_array($permission, $permissions, TRUE)
    );
    return $account;
  }

  public function testFormPermissionsAndRoutes(): void {
    $path = $this->modulePath();
    $routes = Yaml::parseFile("$path/workbc_ssot.routing.yml");
    $permissions = Yaml::parseFile("$path/workbc_ssot.permissions.yml");
    $links = Yaml::parseFile("$path/workbc_ssot.links.menu.yml");
    $services = Yaml::parseFile("$path/workbc_ssot.services.yml");
    $log = Yaml::parseFile(dirname($path, 4) . '/config/sync/views.view.ssot_log.yml');
    $this->assertSame(['\\Drupal\\workbc_ssot\\SsotUploadForms::routes'], $routes['route_callbacks']);
    $this->assertSame(['\\Drupal\\workbc_ssot\\SsotUploadForms::permissions'], $permissions['permission_callbacks']);
    unset($permissions['permission_callbacks']);
    $registry = new SsotUploadForms();
    $upload_routes = $registry->routes();
    $upload_permissions = $registry->permissions();
    $upload_links = SsotUploadForms::menuLinks();
    $ordered_upload_links = $upload_links;
    uasort($ordered_upload_links, static fn(array $a, array $b): int => $a['weight'] <=> $b['weight']);
    $this->assertSame([
      'B.C. Labour Market Outlook: Career Profile',
      'B.C. Labour Market Outlook: Industry Profile',
      'B.C. Labour Market Outlook: Job Openings by Industry',
      'B.C. Labour Market Outlook: Regional Profile',
      'Career Transition Opportunities',
      'High Opportunity Occupations',
      'Labour Force Survey',
      'Labour Market Monthly Update',
      'Top 10 Careers by Aggregate Industry',
      'Skills Data for Career Profiles',
      'Wage Data',
    ], array_values(array_map(static fn(array $link): string => (string) $link['title'], $ordered_upload_links)));
    $forms = [];
    foreach (glob("$path/src/Form/SsotUpload*Form.php") as $file) {
      $class = 'Drupal\\workbc_ssot\\Form\\' . basename($file, '.php');
      $form = new $class();
      $this->assertInstanceOf(SsotUploadFormBase::class, $form);
      $id = $class::getUploadId();
      $title = $class::getUploadTitle();
      $route_name = 'workbc_ssot.' . $id;
      $permission = 'upload ssot datasheet ' . $id;

      $this->assertSame("Upload SSoT datasheet <em>$title</em>.", (string) $upload_permissions[$permission]['title']);
      $this->assertSame('\\' . $class, $upload_routes[$route_name]->getDefault('_form'));
      $this->assertSame('/admin/config/workbc/ssot/upload/' . str_replace('_', '-', $id), $upload_routes[$route_name]->getPath());
      $this->assertSame($title, $upload_routes[$route_name]->getDefault('_title'));
      $this->assertSame('\\' . $class . '::access', $upload_routes[$route_name]->getRequirement('_custom_access'));
      $this->assertSame('workbc_ssot.uploads', $upload_links[$route_name]['parent']);
      $this->assertSame($route_name, $upload_links[$route_name]['route_name']);
      $this->assertSame($title, (string) $upload_links[$route_name]['title']);
      $this->assertSame('workbc_ssot', $upload_links[$route_name]['provider']);
      $this->assertSame('ssot_' . $id . '_form', $form->getFormId());
      $this->assertArrayNotHasKey($permission, $forms);
      $forms[$permission] = $form;
    }
    $this->assertNotEmpty($forms);
    $this->assertCount(count($forms), $upload_routes);
    $this->assertCount(count($forms), $upload_links);
    $this->assertCount(count($forms), $upload_permissions);

    $this->assertSame('workbc_ssot.upload_access:access', $routes['workbc_ssot.uploads']['requirements']['_custom_access']);
    $this->assertSame(SsotUploadAccess::class, $services['services']['workbc_ssot.upload_access']['class']);
    $this->assertSame(['@user.permissions'], $services['services']['workbc_ssot.upload_access']['arguments']);
    $this->assertSame('view.ssot_log.page_1', $links['workbc_ssot.main']['route_name']);
    $this->assertSame('workbc_custom.admin_index', $links['workbc_ssot.uploads']['parent']);
    $this->assertSame('workbc_ssot.uploads', $links['workbc_ssot.uploads']['route_name']);
    $this->assertSame('administer ssot settings', $log['display']['default']['display_options']['access']['options']['perm']);
    $this->assertSame('administer ssot settings', $routes['workbc_ssot.refresh']['requirements']['_permission']);

    $checker = new PermissionAccessCheck();
    $permissions += $upload_permissions;
    foreach ($permissions as &$definition) {
      $definition['provider'] = 'workbc_ssot';
    }
    unset($definition);
    $handler = $this->createMock(PermissionHandlerInterface::class);
    $handler->method('getPermissions')->willReturn($permissions);
    $landing_access = new SsotUploadAccess($handler);
    $log_route = new Route('/log', [], ['_permission' => $log['display']['default']['display_options']['access']['options']['perm']]);
    foreach (array_merge([[], ['administer ssot settings'], ['access administration pages']], array_map(fn($p) => [$p], array_keys($forms))) as $granted) {
      $account = $this->account($granted);
      $landing_result = $landing_access->access($account);
      $this->assertSame((bool) array_intersect($granted, array_merge(['administer ssot settings'], array_keys($forms))), $landing_result->isAllowed());
      $this->assertSame(in_array('administer ssot settings', $granted, TRUE), $checker->access($log_route, $account)->isAllowed());
      $this->assertContains('user.permissions', $landing_result->getCacheContexts());
      foreach ($forms as $permission => $form) {
        $result = $form->access($account);
        $this->assertSame(in_array('administer ssot settings', $granted, TRUE) || in_array($permission, $granted, TRUE), $result->isAllowed());
        $this->assertContains('user.permissions', $result->getCacheContexts());
      }
    }
  }

  public function testFutureFormUsesItsOwnPermission(): void {
    $form = new TestGenericForm();
    $this->assertTrue($form->access($this->account(['upload ssot datasheet generic']))->isAllowed());
    $this->assertFalse($form->access($this->account(['upload ssot datasheet labour_force_survey']))->isAllowed());
  }

  public function testRegistryTracksChangedFormIdentity(): void {
    $reflection = new \ReflectionClass(SsotUploadLmmuForm::class);
    $id = $reflection->getProperty('id');
    $title = $reflection->getProperty('title');
    $original_id = $id->getValue();
    $original_title = $title->getValue();

    try {
      $id->setValue(NULL, 'new_sheet');
      $title->setValue(NULL, 'Renamed upload');
      $registry = new SsotUploadForms();
      $routes = $registry->routes();
      $links = SsotUploadForms::menuLinks();
      $permissions = $registry->permissions();
      $this->assertSame('/admin/config/workbc/ssot/upload/new-sheet', $routes['workbc_ssot.new_sheet']->getPath());
      $this->assertSame('Renamed upload', $routes['workbc_ssot.new_sheet']->getDefault('_title'));
      $this->assertSame('Renamed upload', (string) $links['workbc_ssot.new_sheet']['title']);
      $this->assertSame('Upload SSoT datasheet <em>Renamed upload</em>.', (string) $permissions['upload ssot datasheet new_sheet']['title']);
      $this->assertArrayNotHasKey('workbc_ssot.monthly_labour_market_updates', $routes);
      $this->assertTrue((new SsotUploadLmmuForm())->access($this->account(['upload ssot datasheet new_sheet']))->isAllowed());
    }
    finally {
      $id->setValue(NULL, $original_id);
      $title->setValue(NULL, $original_title);
    }
  }

  public function testLandingDiscoversNewSheetPermissions(): void {
    $handler = $this->createMock(PermissionHandlerInterface::class);
    $handler->method('getPermissions')->willReturn([
      'upload ssot datasheet generic' => ['provider' => 'workbc_ssot'],
      'upload ssot datasheet other' => ['provider' => 'other_module'],
      'other permission' => ['provider' => 'workbc_ssot'],
    ]);
    $access = new SsotUploadAccess($handler);

    $this->assertTrue($access->access($this->account(['upload ssot datasheet generic']))->isAllowed());
    $this->assertTrue($access->access($this->account(['administer ssot settings']))->isAllowed());
    foreach (['upload ssot datasheet other', 'upload ssot datasheet unregistered', 'other permission'] as $permission) {
      $this->assertFalse($access->access($this->account([$permission]))->isAllowed());
    }
  }

}
