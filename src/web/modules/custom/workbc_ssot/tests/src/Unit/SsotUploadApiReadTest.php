<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TempStore\PrivateTempStore;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\workbc_ssot\Form\SsotUploadFormBase;
use Drupal\workbc_ssot\SsotUploadBatch;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Request as FormRequest;

#[Group('workbc_ssot')]
class SsotUploadApiReadTest extends SsotUploadTestBase {

  #[DataProvider('readFailures')]
  public function testReadFailuresBlockUploadsEvenWhenErrorsAreIgnored(string $failure, bool $batch): void {
    $response = match ($failure) {
      'permission' => new Response(403),
      'authentication' => new Response(401),
      'connection' => new ConnectException('Connection refused', new Request('GET', 'http://ssot.test/nocs_nocs')),
      'malformed' => new Response(200, [], '<html>Unavailable</html>'),
      'wrong shape' => new Response(200, [], '{"error":"denied"}'),
      'missing field' => new Response(200, [], '[{"unexpected":123}]'),
      'wrong field type' => new Response(200, [], '[{"noc_2021":true}]'),
      'invalid code' => new Response(200, [], '[{"noc_2021":"unknown"}]'),
      'empty reference' => new Response(200, [], '[]'),
    };
    $history = [];
    $handler = HandlerStack::create(new MockHandler([$response]));
    $handler->push(Middleware::history($history));
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturn('http://ssot.test');
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturn(TRUE);
    $requests = new RequestStack();
    $requests->push(new FormRequest());
    $container = \Drupal::getContainer();
    $container->set('config.factory', $factory);
    $container->set('http_client', new Client(['handler' => $handler]));
    $container->set('logger.factory', $logger);
    $container->set('current_user', $account);
    $container->set('messenger', $this->createMock(MessengerInterface::class));
    $container->set('request_stack', $requests);
    $container->set('cache_contexts_manager', new CacheContextsManager($container, ['user.permissions']));
    $state = new FormState();
    $state->setProgrammed(TRUE);
    $state->setValue('warn_only', TRUE);
    $snapshot = ['version' => 1, 'datasets' => [], 'errors' => [], 'validation_counts' => []];
    try {
      if ($batch) {
        $data = ['job' => [
          'class' => ApiReadTestForm::class, 'values' => $state->getValues(),
          'storage' => ['validation_snapshot' => $snapshot], 'stage' => 'prepare',
          'datasets' => [], 'errors' => [], 'dataset_index' => 0, 'chunk' => 0,
          'processed' => 0, 'total' => 0, 'references' => [],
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
        $stores = $this->createMock(PrivateTempStoreFactory::class);
        $stores->method('get')->willReturn($store);
        $container->set('tempstore.private', $stores);
        $context = [];
        for ($i = 0; $i < 4; $i++) {
          SsotUploadBatch::process('job', $context);
          if ($context['finished'] === 1) {
            break;
          }
        }
        $completed = SsotUploadBatch::completed('job', ApiReadTestForm::class);
        $this->assertFalse($completed['confirmation']);
        $errors = $completed['validation_snapshot']['errors'];
        $this->assertNull($completed['datasets']);
      }
      else {
        $form = new ApiReadTestForm();
        $build = [];
        $form->validateForm($build, $state);
        $errors = $state->get('validation_snapshot')['errors'];
        $this->assertNotEmpty($state->getErrors());
      }
      $this->assertCount(1, $history);
      $this->assertSame('GET', $history[0]['request']->getMethod(), 'No write attempted after a reference read failure.');
      $message = implode(' ', $errors);
      $this->assertStringContainsString('site administrator', $message);
      $this->assertStringContainsString('No SSoT data was written.', $message);
      if (in_array($failure, ['permission', 'authentication'], TRUE)) {
        $this->assertStringContainsString('check the SSoT API permissions', $message);
      }
    }
    finally {
      $state->clearErrors();
    }
  }

  public static function readFailures(): array {
    $cases = [];
    foreach (['permission', 'authentication', 'connection', 'malformed', 'wrong shape', 'missing field', 'wrong field type', 'invalid code', 'empty reference'] as $failure) {
      foreach ([FALSE, TRUE] as $batch) {
        $cases[$failure . ($batch ? ' batch' : ' direct')] = [$failure, $batch];
      }
    }
    return $cases;
  }

}

class ApiReadTestForm extends SsotUploadFormBase {

  protected static string $id = 'api_read_test';
  protected static string $title = 'API failure fixture';
  protected array $toc = [
    'example' => [
      'sheet' => 'Data', 'shape' => 'table', 'range' => 'A2:A2',
      'fields' => ['noc' => ['type' => 'noc']],
    ],
  ];

  public function prepareValidation(FormStateInterface $form_state): void {
    $form_state->set('datasets', ['example' => ['rows' => [['noc' => '00018']], 'first_row' => 2]]);
  }

  public function recordValidationAttempt(FormStateInterface $form_state, bool $pending = FALSE): void {
    $snapshot = $form_state->get('validation_snapshot');
    $snapshot['errors'] = array_values(array_map('strval', $form_state->getErrors()));
    $form_state->set('validation_snapshot', $snapshot);
  }

}
