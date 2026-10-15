<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\MembershipUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the CiviCRM membership lookups and cancellation.
 */
#[CoversClass(MembershipUpdater::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class MembershipUpdaterTest extends CivicrmUnitTestBase {

  /**
   * Builds the updater.
   */
  protected function buildUpdater(bool $initialized = TRUE): MembershipUpdater {
    $updater = new MembershipUpdater(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->loggerFactory(),
      $this->civicrmHelper($initialized),
    );
    $updater->setStringTranslation($this->getStringTranslationStub());
    return $updater;
  }

  /**
   * Builds an order.
   */
  protected function order(int $id = 42): OrderInterface {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn($id);
    return $order;
  }

  /**
   * @legacy-covers ::findExistingMembership
   */
  public function testFindExistingMembership(): void {
    $membership = ['id' => 9, 'status_id' => 2, 'join_date' => '2025-01-01', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31'];
    FakeCivicrm::on('Membership', 'get', [$membership]);

    $this->assertSame($membership, $this->buildUpdater()->findExistingMembership(5, 3));
    $call = FakeCivicrm::calls('Membership', 'get')[0];
    $this->assertSame([
      ['contact_id', '=', 5],
      ['membership_type_id', '=', 3],
      ['status_id:name', 'IN', ['New', 'Current', 'Grace']],
    ], $call->where());
  }

  /**
   * @legacy-covers ::findExistingMembership
   */
  public function testFindExistingMembershipNone(): void {
    $this->assertNull($this->buildUpdater()->findExistingMembership(5, 3));
  }

  /**
   * @legacy-covers ::findExistingMembership
   */
  public function testFindExistingMembershipWithoutCivicrm(): void {
    $this->assertNull($this->buildUpdater(FALSE)->findExistingMembership(5, 3));
    $this->assertSame([], FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::findExistingMembership
   */
  public function testFindExistingMembershipError(): void {
    FakeCivicrm::on('Membership', 'get', new \CRM_Core_Exception('refused'));
    $this->assertNull($this->buildUpdater()->findExistingMembership(5, 3));
    $this->assertSame(['Error finding existing membership: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::getMembershipTypeDetails
   */
  public function testGetMembershipTypeDetails(): void {
    $type = ['id' => 3, 'name' => 'Print', 'financial_type_id' => 2, 'duration_unit' => 'year', 'duration_interval' => 1, 'period_type' => 'rolling'];
    FakeCivicrm::on('MembershipType', 'get', [$type]);
    $updater = $this->buildUpdater();

    $this->assertSame($type, $updater->getMembershipTypeDetails(3));
    $this->assertSame(3, FakeCivicrm::calls('MembershipType', 'get')[0]->whereValue('id'));

    FakeCivicrm::on('MembershipType', 'get', []);
    $this->assertNull($updater->getMembershipTypeDetails(4));
  }

  /**
   * @legacy-covers ::getMembershipTypeDetails
   */
  public function testGetMembershipTypeDetailsWithoutCivicrmOrOnError(): void {
    $this->assertNull($this->buildUpdater(FALSE)->getMembershipTypeDetails(3));

    FakeCivicrm::on('MembershipType', 'get', new \CRM_Core_Exception('refused'));
    $this->assertNull($this->buildUpdater()->getMembershipTypeDetails(3));
    $this->assertSame(['Error getting membership type details: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::cancelMembershipById
   * @legacy-covers ::getMembershipStatusId
   */
  public function testCancelMembershipById(): void {
    FakeCivicrm::on('MembershipStatus', 'get', [['id' => 6]]);
    FakeCivicrm::on('Membership', 'update', [['id' => 9]]);

    $this->assertTrue($this->buildUpdater()->cancelMembershipById(9, $this->order()));
    $status = FakeCivicrm::calls('MembershipStatus', 'get')[0];
    $this->assertSame([['name', '=', 'Cancelled'], ['is_active', '=', TRUE]], $status->where());
    $update = FakeCivicrm::calls('Membership', 'update')[0];
    $this->assertSame(9, $update->whereValue('id'));
    $this->assertSame([
      'status_id' => 6,
      'is_override' => TRUE,
      'source' => 'Commerce Order #42 (Cancelled)',
    ], $update->values());
    $this->assertSame(['Cancelled CiviCRM membership 9 for order 42'], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::cancelMembershipById
   * @legacy-covers ::getMembershipStatusId
   */
  public function testCancelMembershipByIdWithoutStatusOrRows(): void {
    // No Cancelled status: the update carries none; no row updated: FALSE.
    $this->assertFalse($this->buildUpdater()->cancelMembershipById(9, $this->order()));
    $this->assertNull(FakeCivicrm::calls('Membership', 'update')[0]->values()['status_id']);
  }

  /**
   * @legacy-covers ::cancelMembershipById
   * @legacy-covers ::getMembershipStatusId
   */
  public function testCancelMembershipByIdErrors(): void {
    $this->assertFalse($this->buildUpdater(FALSE)->cancelMembershipById(9, $this->order()));
    $this->assertSame([], FakeCivicrm::$actions);

    FakeCivicrm::on('MembershipStatus', 'get', new \CRM_Core_Exception('no status'));
    FakeCivicrm::on('Membership', 'update', new \CRM_Core_Exception('refused'));
    $this->assertFalse($this->buildUpdater()->cancelMembershipById(9, $this->order()));
    $this->assertSame([
      'Error getting membership status ID for Cancelled: no status',
      'Error cancelling CiviCRM membership 9: refused',
    ], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::cancelMembershipFromOrder
   */
  public function testCancelMembershipFromOrder(): void {
    $updater = $this->buildUpdater();

    $this->assertNull($updater->cancelMembershipFromOrder(5, 3, $this->order()));
    $this->assertSame(['No existing membership found for cancellation for contact 5, type 3'], $this->logger->messages('warning'));

    FakeCivicrm::on('Membership', 'get', [['id' => '9']]);
    FakeCivicrm::on('Membership', 'update', [['id' => 9]]);
    $this->assertSame(9, $updater->cancelMembershipFromOrder(5, 3, $this->order()));

    FakeCivicrm::on('Membership', 'update', []);
    $this->assertNull($updater->cancelMembershipFromOrder(5, 3, $this->order()));
  }

  /**
   * @legacy-covers ::getMembershipTypes
   */
  public function testGetMembershipTypes(): void {
    FakeCivicrm::on('MembershipType', 'get', [
      ['name' => 'Print', 'title' => 'Print subscription'],
      ['name' => 'Online', 'title' => 'Online subscription'],
    ]);

    $options = array_map('strval', $this->buildUpdater()->getMembershipTypes());
    $this->assertSame([
      '' => '- Select a membership type -',
      'Print' => 'Print subscription',
      'Online' => 'Online subscription',
    ], $options);
    $call = FakeCivicrm::calls('MembershipType', 'get')[0];
    $this->assertSame([['is_active', '=', TRUE]], $call->where());
    $this->assertSame([['title', 'ASC']], $call->argumentsOf('addOrderBy'));
  }

  /**
   * @legacy-covers ::getMembershipTypes
   */
  public function testGetMembershipTypesWithoutCivicrmOrOnError(): void {
    $this->assertSame([], $this->buildUpdater(FALSE)->getMembershipTypes());
    $this->assertSame(['Failed to initialize CiviCRM for getting membership types'], $this->logger->messages('error'));

    FakeCivicrm::on('MembershipType', 'get', new \CRM_Core_Exception('refused'));
    $this->assertSame(['' => 'Error loading membership types'], array_map('strval', $this->buildUpdater()->getMembershipTypes()));
    $this->assertSame('Error getting membership types: refused', $this->logger->messages('error')[1]);
  }

}
