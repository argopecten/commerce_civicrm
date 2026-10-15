<?php

namespace Drupal\commerce_civicrm\Event;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\EventDispatcher\Event;

/**
 * Event fired when a placed order's relationships go to CiviCRM.
 *
 * Dispatched as CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM once the contacts
 * are recorded on the order's profiles, right after the delivery details.
 * Subscribers name the relationship type per shipment, relating its contact
 * to the buyer's, and the relationships to end-date, by type and the contact
 * that is contact B; the buyer's contact is contact A of both. A shipment
 * whose profile records the buyer's contact, or none, gets no relationship;
 * what subscribers leave unset is not written.
 */
class RelationshipsEvent extends Event {

  /**
   * The relationship type names (name_a_b), by shipment delta.
   */
  protected array $types = [];

  /**
   * The relationships to end-date, each [type name_a_b, contact B].
   */
  protected array $ends = [];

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
   * Relates a shipment's contact to the buyer's by a relationship type.
   *
   * @param int $delta
   *   The shipment's delta in getShipments().
   * @param string $type
   *   The relationship type's name_a_b; the buyer's contact is contact A.
   */
  public function setRelationshipType(int $delta, string $type): void {
    $this->types[$delta] = $type;
  }

  /**
   * Gets the relationship type names, by shipment delta.
   */
  public function getRelationshipTypes(): array {
    return $this->types;
  }

  /**
   * End-dates the buyer's relationship of a type to a contact.
   *
   * @param string $type
   *   The relationship type's name_a_b; the buyer's contact is contact A.
   * @param int $contact_id
   *   The CiviCRM contact that is contact B.
   */
  public function endRelationship(string $type, int $contact_id): void {
    $this->ends[] = [$type, $contact_id];
  }

  /**
   * Gets the relationships to end-date, each [type name_a_b, contact B].
   */
  public function getRelationshipsToEnd(): array {
    return $this->ends;
  }

}
