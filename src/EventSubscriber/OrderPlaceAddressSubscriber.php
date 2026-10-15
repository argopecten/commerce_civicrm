<?php

namespace Drupal\commerce_civicrm\EventSubscriber;

use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Writes a placed order's profiles to the CiviCRM Addresses.
 *
 * On commerce_order.place.post_transition, below the priority of Commerce's
 * AddressBookSubscriber (100): by then the order's profiles are copied into
 * the address book and each carries the id of its address-book profile
 * (address_book_profile_id), which the CiviCRM Address is linked to.
 */
class OrderPlaceAddressSubscriber implements EventSubscriberInterface {

  /**
   * Constructs an OrderPlaceAddressSubscriber object.
   */
  public function __construct(
    protected readonly ContactSync $contactSync,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'commerce_order.place.post_transition' => ['onPlace', 50],
    ];
  }

  /**
   * Writes the billing and shipping profiles to the CiviCRM Addresses.
   */
  public function onPlace(WorkflowTransitionEvent $event): void {
    $order = $event->getEntity();
    if ($order instanceof OrderInterface) {
      $this->contactSync->writeOrderAddresses($order);
    }
  }

}
