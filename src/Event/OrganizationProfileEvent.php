<?php

namespace Drupal\commerce_civicrm\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\profile\Entity\ProfileInterface;

/**
 * Event fired when an Organization contact's values go to a customer profile.
 *
 * Dispatched as CommerceCivicrmEvents::ORGANIZATION_TO_PROFILE for every
 * address-book profile linked to the contact's Addresses under Billing or
 * Archive_Billing, after the contact's name or custom values changed in
 * CiviCRM. Subscribers set the profile's fields from the contact values and
 * mark the profile changed; the module saves it.
 */
class OrganizationProfileEvent extends Event {

  /**
   * Whether a subscriber changed the profile.
   */
  protected bool $profileChanged = FALSE;

  /**
   * Constructs the event.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $profile
   *   The address-book profile.
   * @param int $contactId
   *   The CiviCRM Organization contact ID.
   * @param array $contactValues
   *   CiviCRM Contact API4 values: 'organization_name' and every custom
   *   field of the contact, keyed 'Group_name.Field_name'.
   */
  public function __construct(
    protected readonly ProfileInterface $profile,
    protected readonly int $contactId,
    protected readonly array $contactValues,
  ) {}

  /**
   * Gets the address-book profile.
   */
  public function getProfile(): ProfileInterface {
    return $this->profile;
  }

  /**
   * Gets the CiviCRM Organization contact ID.
   */
  public function getContactId(): int {
    return $this->contactId;
  }

  /**
   * Gets the contact values.
   */
  public function getContactValues(): array {
    return $this->contactValues;
  }

  /**
   * Marks the profile changed, so it is saved.
   */
  public function markProfileChanged(): void {
    $this->profileChanged = TRUE;
  }

  /**
   * Whether a subscriber changed the profile.
   */
  public function isProfileChanged(): bool {
    return $this->profileChanged;
  }

}
