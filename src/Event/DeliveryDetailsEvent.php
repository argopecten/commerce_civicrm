<?php

namespace Drupal\commerce_civicrm\Event;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\EventDispatcher\Event;

/**
 * Event fired when a placed order's delivery details go to CiviCRM.
 *
 * Dispatched as CommerceCivicrmEvents::DELIVERY_DETAILS_TO_CRM once the
 * contacts are recorded on the order's profiles. Subscribers set the delivery
 * phone per shipment and the delivery e-mail; what they leave unset is not
 * written.
 */
class DeliveryDetailsEvent extends Event {

  /**
   * The delivery phones, by shipment delta.
   */
  protected array $phones = [];

  /**
   * The delivery e-mail; NULL when none.
   */
  protected ?string $deliveryEmail = NULL;

  /**
   * Constructs the event.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order being placed.
   * @param array $shipments
   *   The order's shipments, by delta, each with 'shipment' (the
   *   commerce_shipment entity), 'profile' (its shipping profile) and
   *   'contact_id' (the CiviCRM contact that profile records, or NULL).
   * @param int|null $buyerContactId
   *   The CiviCRM contact of the order's customer.
   */
  public function __construct(
    protected readonly OrderInterface $order,
    protected readonly array $shipments,
    protected readonly ?int $buyerContactId,
  ) {}

  /**
   * Gets the order.
   */
  public function getOrder(): OrderInterface {
    return $this->order;
  }

  /**
   * Gets the order's shipments, their shipping profiles and contacts.
   */
  public function getShipments(): array {
    return $this->shipments;
  }

  /**
   * Gets the CiviCRM contact of the order's customer.
   */
  public function getBuyerContactId(): ?int {
    return $this->buyerContactId;
  }

  /**
   * Sets the delivery phone of one shipment.
   *
   * @param int $delta
   *   The shipment's delta in getShipments().
   * @param string $phone
   *   The phone number as the customer entered it.
   */
  public function setPhone(int $delta, string $phone): void {
    $this->phones[$delta] = $phone;
  }

  /**
   * Gets the delivery phones, by shipment delta.
   */
  public function getPhones(): array {
    return $this->phones;
  }

  /**
   * Sets the delivery e-mail, written to the buyer's contact.
   */
  public function setDeliveryEmail(string $email): void {
    $this->deliveryEmail = $email;
  }

  /**
   * Gets the delivery e-mail; NULL when none.
   */
  public function getDeliveryEmail(): ?string {
    return $this->deliveryEmail;
  }

}
