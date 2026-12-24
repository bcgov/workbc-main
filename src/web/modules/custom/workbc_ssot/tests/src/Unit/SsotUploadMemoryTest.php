<?php

namespace Drupal\Tests\workbc_ssot\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\workbc_ssot\SsotUploadMemory;
use PHPUnit\Framework\Attributes\Group;

#[Group('workbc_ssot')]
class SsotUploadMemoryTest extends UnitTestCase {

  protected function setUp(): void {
    parent::setUp();
    \Drupal::setContainer(new ContainerBuilder());
  }

  public function testMeasureReturnsOperationResultAndLogsMetrics(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())
      ->method('info')
      ->with(
        $this->stringContains('SSoT upload memory @stage'),
        $this->callback(static fn(array $context): bool =>
          $context['@stage'] === 'workbook_preparation' &&
          $context['@datasheet'] === 'test_sheet' &&
          $context['@attempt'] === 123 &&
          $context['@endpoint'] === 'all' &&
          $context['@rows'] === 10 &&
          is_numeric($context['@used_peak']) &&
          is_numeric($context['@allocated_peak']) &&
          is_numeric($context['@elapsed_ms'])
        )
      );

    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('workbc')->willReturn($logger);
    \Drupal::getContainer()->set('logger.factory', $factory);

    $result = SsotUploadMemory::measure(
      'workbook_preparation',
      static fn(): string => 'prepared',
      ['datasheet' => 'test_sheet', 'attempt' => 123, 'endpoint' => 'all', 'rows' => static fn(): int => 10]
    );

    $this->assertSame('prepared', $result);
  }

  public function testMeasureLogsMetricsWhenOperationThrows(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())->method('info');

    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('workbc')->willReturn($logger);
    \Drupal::getContainer()->set('logger.factory', $factory);

    $this->expectException(\RuntimeException::class);
    SsotUploadMemory::measure('failed_stage', static function (): void {
      throw new \RuntimeException('Stage failed.');
    });
  }

}
