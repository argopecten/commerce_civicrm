<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use Drupal\Tests\commerce_civicrm\Unit\Fake\RecordingLogger;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * The base of the unit tests that run the module's calls to CiviCRM.
 *
 * Every test runs against the fake CiviCRM API (FakeCivicrm), in a process
 * of its own: the concrete class carries #[RunTestsInSeparateProcesses].
 */
abstract class CivicrmUnitTestBase extends UnitTestCase {

  /**
   * The commerce_civicrm log channel.
   */
  protected RecordingLogger $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!(new \ReflectionClass(static::class))->getAttributes(RunTestsInSeparateProcesses::class)) {
      $this->fail(static::class . ' runs the fake CiviCRM API: it needs #[RunTestsInSeparateProcesses].');
    }
    FakeCivicrm::install();
    $this->logger = new RecordingLogger();
  }

  /**
   * A logger factory giving the commerce_civicrm channel.
   */
  protected function loggerFactory(): LoggerChannelFactoryInterface&MockObject {
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('commerce_civicrm')->willReturn($this->logger);
    return $factory;
  }

  /**
   * A CivicrmHelper whose CiviCRM starts, or does not.
   */
  protected function civicrmHelper(bool $initialized = TRUE): CivicrmHelper&MockObject {
    $helper = $this->createMock(CivicrmHelper::class);
    $helper->method('initialize')->willReturn($initialized);
    return $helper;
  }

  /**
   * A config factory holding commerce_civicrm.settings.
   *
   * @param array $settings
   *   The settings by dotted key, e.g. 'membership.date_mode'.
   */
  protected function settings(array $settings): ConfigFactoryInterface {
    return $this->getConfigFactoryStub(['commerce_civicrm.settings' => $settings]);
  }

}
