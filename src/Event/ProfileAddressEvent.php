<?php

namespace Drupal\commerce_civicrm\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\profile\Entity\ProfileInterface;

/**
 * Event fired when a CiviCRM Address is written to a customer profile.
 *
 * Dispatched as CommerceCivicrmEvents::ADDRESS_TO_PROFILE before the profile
 * is saved.
 */
class ProfileAddressEvent extends Event {

  /**
   * Constructs the event.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $profile
   *   The customer profile, its address already set from the Address.
   * @param array $crmAddress
   *   The CiviCRM Address API4 values: 'id', 'street_address', 'city',
   *   'postal_code', 'country_id:name' (the ISO code).
   */
  public function __construct(
    protected readonly ProfileInterface $profile,
    protected readonly array $crmAddress,
  ) {}

  /**
   * Gets the customer profile.
   */
  public function getProfile(): ProfileInterface {
    return $this->profile;
  }

  /**
   * Gets the CiviCRM Address values.
   */
  public function getCrmAddress(): array {
    return $this->crmAddress;
  }

}
