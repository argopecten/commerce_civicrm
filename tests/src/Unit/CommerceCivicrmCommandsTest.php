<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Drush\Commands\CommerceCivicrmCommands;
use Drupal\commerce_civicrm\Service\OrderCivicrmUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\RecordingLogger;
use Drupal\Tests\UnitTestCase;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the drush command that replays orders into CiviCRM.
 */
#[CoversClass(CommerceCivicrmCommands::class)]
#[Group('commerce_civicrm')]
class CommerceCivicrmCommandsTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * Each order named is replayed; a missing one is reported.
   */
  public function testProcessOrder(): void {
    $orders = [];
    foreach ([128 => ['contributions' => [300]], 129 => []] as $id => $records) {
      $orders[$id] = $this->createMock(OrderInterface::class);
      $orders[$id]->method('id')->willReturn($id);
    }
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(static fn ($id) => $orders[(int) $id] ?? NULL);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('commerce_order')->willReturn($storage);

    $processed = [];
    $updater = $this->createMock(OrderCivicrmUpdater::class);
    $updater->method('replayOrder')->willReturnCallback(static function (OrderInterface $order, array $context) use (&$processed): array {
      $processed[] = [$order->id(), $context];
      return $order->id() === 128 ? ['contributions' => [300]] : [];
    });

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $container->set('commerce_civicrm.order_civicrm_updater', $updater);
    \Drupal::setContainer($container);

    $log = new RecordingLogger();
    $logger = new DrushLoggerManager();
    $logger->add('test', $log);
    $command = new CommerceCivicrmCommands();
    $command->setLogger($logger);

    $command->processOrder(' 128, 129,,130 ');

    $this->assertSame([
      [128, ['trigger' => 'drush']],
      [129, ['trigger' => 'drush']],
    ], $processed);
    $this->assertSame([
      ['success', 'Order 128: {"contributions":[300]}'],
      ['warning', 'Order 129: no CiviCRM records created (see the commerce_civicrm log channel).'],
      ['error', 'Order 130 not found.'],
    ], $log->records);
  }

}
