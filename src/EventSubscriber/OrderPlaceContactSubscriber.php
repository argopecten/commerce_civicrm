<?php

namespace Drupal\commerce_civicrm\EventSubscriber;

use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Records the CiviCRM contact on an order's customer profiles at placement.
 *
 * On commerce_order.place.pre_transition, before Commerce copies the order's
 * profiles into the address book (commerce_order.place.post_transition), so
 * a copy it makes carries the recorded contact. The billing profile's names
 * reach CiviCRM here and nowhere earlier.
 */
class OrderPlaceContactSubscriber implements EventSubscriberInterface {

  /**
   * Constructs an OrderPlaceContactSubscriber object.
   */
  public function __construct(
    protected readonly ContactSync $contactSync,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'commerce_order.place.pre_transition' => ['onPlace'],
    ];
  }

  /**
   * Records the contacts and writes the billing names.
   */
  public function onPlace(WorkflowTransitionEvent $event): void {
    $order = $event->getEntity();
    if ($order instanceof OrderInterface) {
      $this->contactSync->recordOrderContacts($order);
    }
  }

}
