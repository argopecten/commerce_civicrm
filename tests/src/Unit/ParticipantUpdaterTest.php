<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ParticipantUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the cancellation of a CiviCRM event participant.
 */
#[CoversClass(ParticipantUpdater::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ParticipantUpdaterTest extends CivicrmUnitTestBase {

  /**
   * Builds an order.
   */
  protected function order(): OrderInterface {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn(42);
    return $order;
  }

  /**
   * @legacy-covers ::cancelParticipant
   */
  public function testCancelParticipant(): void {
    FakeCivicrm::on('Participant', 'update', [['id' => 7]]);
    $updater = new ParticipantUpdater($this->loggerFactory(), $this->civicrmHelper());

    $this->assertTrue($updater->cancelParticipant(7, $this->order()));
    $call = FakeCivicrm::calls('Participant', 'update')[0];
    $this->assertSame(7, $call->whereValue('id'));
    $this->assertSame(['status_id:name' => 'Cancelled', 'source' => 'Commerce Order #42 (Cancelled)'], $call->values());
    $this->assertSame(['Cancelled CiviCRM participant 7 for order 42'], $this->logger->messages('info'));

    FakeCivicrm::on('Participant', 'update', []);
    $this->assertFalse($updater->cancelParticipant(7, $this->order()));
  }

  /**
   * @legacy-covers ::cancelParticipant
   */
  public function testCancelParticipantWithoutCivicrmOrOnError(): void {
    $this->assertFalse((new ParticipantUpdater($this->loggerFactory(), $this->civicrmHelper(FALSE)))->cancelParticipant(7, $this->order()));
    $this->assertSame([], FakeCivicrm::$actions);

    FakeCivicrm::on('Participant', 'update', new \CRM_Core_Exception('refused'));
    $this->assertFalse((new ParticipantUpdater($this->loggerFactory(), $this->civicrmHelper()))->cancelParticipant(7, $this->order()));
    $this->assertSame(['Error cancelling participant 7: refused'], $this->logger->messages('error'));
  }

}
