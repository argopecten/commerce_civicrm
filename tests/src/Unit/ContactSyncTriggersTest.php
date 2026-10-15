<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\EventSubscriber\OrderPlaceAddressSubscriber;
use Drupal\commerce_civicrm\EventSubscriber\OrderPlaceContactSubscriber;
use Drupal\commerce_civicrm\Hook\AccountHooks;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests when the order placement and the account hooks run the contact sync.
 */
#[CoversClass(OrderPlaceAddressSubscriber::class)]
#[CoversClass(OrderPlaceContactSubscriber::class)]
#[CoversClass(AccountHooks::class)]
#[Group('commerce_civicrm')]
class ContactSyncTriggersTest extends TestCase {

  /**
   * A transition event of an entity.
   */
  protected function transition(object $entity): WorkflowTransitionEvent {
    $event = $this->createMock(WorkflowTransitionEvent::class);
    $event->method('getEntity')->willReturn($entity);
    return $event;
  }

  /**
   * The placed order's contacts are recorded before the placement.
   */
  public function testOrderPlaceContactSubscriber(): void {
    $this->assertSame(['commerce_order.place.pre_transition' => ['onPlace']], OrderPlaceContactSubscriber::getSubscribedEvents());

    $order = $this->createMock(OrderInterface::class);
    $sync = $this->createMock(ContactSync::class);
    $sync->expects($this->once())->method('recordOrderContacts')->with($order);
    $subscriber = new OrderPlaceContactSubscriber($sync);
    $subscriber->onPlace($this->transition($order));
    // Another entity's placement: nothing.
    $subscriber->onPlace($this->transition($this->createMock(ContentEntityInterface::class)));
  }

  /**
   * The placed order's addresses are written after the placement.
   */
  public function testOrderPlaceAddressSubscriber(): void {
    $this->assertSame(['commerce_order.place.post_transition' => ['onPlace', 50]], OrderPlaceAddressSubscriber::getSubscribedEvents());

    $order = $this->createMock(OrderInterface::class);
    $sync = $this->createMock(ContactSync::class);
    $sync->expects($this->once())->method('writeOrderAddresses')->with($order);
    $subscriber = new OrderPlaceAddressSubscriber($sync);
    $subscriber->onPlace($this->transition($order));
    $subscriber->onPlace($this->transition($this->createMock(ContentEntityInterface::class)));
  }

  /**
   * A new account and a login link the account; a new account gets profiles.
   */
  public function testAccountHooks(): void {
    $account = $this->createMock(UserInterface::class);
    $sync = $this->createMock(ContactSync::class);
    $sync->expects($this->exactly(2))->method('linkAccount')->with($account);
    $sync->expects($this->once())->method('createAccountProfiles')->with($account);

    $hooks = new AccountHooks($sync);
    $hooks->linkNewAccount($account);
    $hooks->linkAccountAtLogin($account);
    $hooks->profilesOfNewAccount($account);
  }

}
