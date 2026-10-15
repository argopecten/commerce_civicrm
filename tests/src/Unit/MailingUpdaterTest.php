<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\MailingUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the CiviCRM mailing group subscriptions of an order.
 */
#[CoversClass(MailingUpdater::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class MailingUpdaterTest extends CivicrmUnitTestBase {

  /**
   * Builds the updater.
   */
  protected function buildUpdater(bool $initialized = TRUE): MailingUpdater {
    return new MailingUpdater($this->createMock(EntityTypeManagerInterface::class), $this->loggerFactory(), $this->civicrmHelper($initialized));
  }

  /**
   * @legacy-covers ::addContactToMailingGroup
   * @legacy-covers ::checkGroupMembership
   * @legacy-covers ::sendDoubleOptInEmail
   * @legacy-covers ::sendWelcomeMessage
   */
  #[DataProvider('addProvider')]
  public function testAddContactToMailingGroup(?string $existing_status, array $preferences, string $action, array $values, array $info): void {
    if ($existing_status !== NULL) {
      FakeCivicrm::on('GroupContact', 'get', [['id' => 1, 'status' => $existing_status]]);
    }
    FakeCivicrm::on('GroupContact', $action, [['id' => 1]]);

    $this->assertTrue($this->buildUpdater()->addContactToMailingGroup(5, 8, $preferences));
    $call = FakeCivicrm::calls('GroupContact', $action)[0];
    $this->assertSame($values, $call->values());
    if ($action === 'update') {
      $this->assertSame([['contact_id', '=', 5], ['group_id', '=', 8]], $call->where());
    }
    $this->assertSame($info, $this->logger->messages('info'));
  }

  public static function addProvider(): array {
    $saved = static fn (string $status): string => "Mailing group subscription saved for contact 5, group 8 with status $status";
    return [
      'not in the group: added' => [
        NULL, [], 'create',
        ['contact_id' => 5, 'group_id' => 8, 'status' => 'Added'],
        [$saved('Added')],
      ],
      'with a source, a welcome message' => [
        NULL, ['source' => 'Commerce Order #42', 'send_welcome' => TRUE], 'create',
        ['contact_id' => 5, 'group_id' => 8, 'status' => 'Added', 'source' => 'Commerce Order #42'],
        ['Welcome message requested for contact 5, group 8 -- not yet implemented', $saved('Added')],
      ],
      'double opt-in: pending, no welcome message' => [
        NULL, ['double_opt_in' => TRUE, 'send_welcome' => TRUE], 'create',
        ['contact_id' => 5, 'group_id' => 8, 'status' => 'Pending'],
        ['Double opt-in email requested for contact 5, group 8 -- not yet implemented', $saved('Pending')],
      ],
      'removed earlier: back in' => [
        'Removed', [], 'update',
        ['status' => 'Added'],
        [$saved('Added')],
      ],
      'in the group, update asked for' => [
        'Pending', ['update_existing' => TRUE], 'update',
        ['status' => 'Added'],
        [$saved('Added')],
      ],
    ];
  }

  /**
   * @legacy-covers ::addContactToMailingGroup
   */
  public function testAddContactAlreadyInGroup(): void {
    FakeCivicrm::on('GroupContact', 'get', [['id' => 1, 'status' => 'Added']]);
    $this->assertTrue($this->buildUpdater()->addContactToMailingGroup(5, 8));
    $this->assertSame(['GroupContact.get'], FakeCivicrm::callNames());
    $this->assertSame(['Contact 5 is already in mailing group 8; update not requested'], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::addContactToMailingGroup
   */
  public function testAddContactNoResult(): void {
    $this->assertFalse($this->buildUpdater()->addContactToMailingGroup(5, 8));
    $this->assertSame(['Mailing group subscription returned no results for contact 5, group 8'], $this->logger->messages('warning'));
  }

  /**
   * @legacy-covers ::addContactToMailingGroup
   * @legacy-covers ::checkGroupMembership
   */
  public function testAddContactWithoutCivicrmOrOnError(): void {
    $this->assertFalse($this->buildUpdater(FALSE)->addContactToMailingGroup(5, 8));
    $this->assertSame(['Failed to initialize CiviCRM for mailing group subscription'], $this->logger->messages('error'));

    FakeCivicrm::on('GroupContact', 'get', new \CRM_Core_Exception('no read'));
    FakeCivicrm::on('GroupContact', 'create', new \CRM_Core_Exception('refused'));
    $this->assertFalse($this->buildUpdater()->addContactToMailingGroup(5, 8));
    $this->assertSame([
      'Error checking mailing group membership for contact 5, group 8: no read',
      'Error adding contact 5 to mailing group 8: refused',
    ], array_slice($this->logger->messages('error'), 1));
  }

  /**
   * @legacy-covers ::checkGroupMembership
   */
  public function testCheckGroupMembershipWithoutCivicrm(): void {
    $this->assertNull($this->buildUpdater(FALSE)->checkGroupMembership(5, 8));
    $this->assertSame([], FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::removeContactFromMailingGroup
   */
  public function testRemoveContactFromMailingGroup(): void {
    FakeCivicrm::on('GroupContact', 'get', [['id' => 1, 'status' => 'Added']]);
    $this->assertTrue($this->buildUpdater()->removeContactFromMailingGroup(5, 8));
    $call = FakeCivicrm::calls('GroupContact', 'update')[0];
    $this->assertSame([['contact_id', '=', 5], ['group_id', '=', 8]], $call->where());
    $this->assertSame(['status' => 'Removed'], $call->values());
    $this->assertSame(['Removed contact 5 from mailing group 8'], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::removeContactFromMailingGroup
   */
  public function testRemoveContactNotOrNoLongerInGroup(): void {
    $updater = $this->buildUpdater();
    $this->assertTrue($updater->removeContactFromMailingGroup(5, 8));

    FakeCivicrm::on('GroupContact', 'get', [['id' => 1, 'status' => 'Removed']]);
    $this->assertTrue($updater->removeContactFromMailingGroup(5, 8));

    $this->assertSame([], FakeCivicrm::calls('GroupContact', 'update'));
    $this->assertSame([
      'No mailing group membership found for contact 5, group 8',
      'Contact 5 already removed from mailing group 8',
    ], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::removeContactFromMailingGroup
   */
  public function testRemoveContactWithoutCivicrmOrOnError(): void {
    $this->assertFalse($this->buildUpdater(FALSE)->removeContactFromMailingGroup(5, 8));
    $this->assertSame(['Failed to initialize CiviCRM for mailing group removal'], $this->logger->messages('error'));

    FakeCivicrm::on('GroupContact', 'get', [['id' => 1, 'status' => 'Added']]);
    FakeCivicrm::on('GroupContact', 'update', new \CRM_Core_Exception('refused'));
    $this->assertFalse($this->buildUpdater()->removeContactFromMailingGroup(5, 8));
    $this->assertSame('Error removing contact 5 from mailing group 8: refused', $this->logger->messages('error')[1]);
  }

  /**
   * @legacy-covers ::processMailingSubscriptionFromOrder
   */
  public function testProcessMailingSubscriptionFromOrder(): void {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn(42);
    FakeCivicrm::on('GroupContact', 'create', [['id' => 1]]);
    $updater = $this->buildUpdater();

    $this->assertTrue($updater->processMailingSubscriptionFromOrder(5, 8, $order));
    $this->assertSame('Commerce Order #42', FakeCivicrm::calls('GroupContact', 'create')[0]->values()['source']);

    $this->assertTrue($updater->processMailingSubscriptionFromOrder(5, 8, $order, ['source' => 'Gift']));
    $this->assertSame('Gift', FakeCivicrm::calls('GroupContact', 'create')[1]->values()['source']);
  }

}
