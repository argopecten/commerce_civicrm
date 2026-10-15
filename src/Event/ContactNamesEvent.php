<?php

namespace Drupal\commerce_civicrm\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\profile\Entity\ProfileInterface;

/**
 * Event fired when names travel between a customer profile and a contact.
 *
 * Dispatched as CommerceCivicrmEvents::CONTACT_NAMES_TO_CRM with the values
 * about to be written to the contact, and as
 * CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE with the contact's values
 * being written to the profile.
 */
class ContactNamesEvent extends Event {

  /**
   * Whether a subscriber changed the profile.
   */
  protected bool $profileChanged = FALSE;

  /**
   * Constructs the event.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $profile
   *   The customer profile.
   * @param int $contactId
   *   The CiviCRM contact ID.
   * @param array $contactValues
   *   CiviCRM Contact API4 values: 'first_name', 'last_name' and, towards
   *   the profile, 'prefix_id:label'.
   */
  public function __construct(
    protected readonly ProfileInterface $profile,
    protected readonly int $contactId,
    protected array $contactValues,
  ) {}

  /**
   * Gets the customer profile.
   */
  public function getProfile(): ProfileInterface {
    return $this->profile;
  }

  /**
   * Gets the CiviCRM contact ID.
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
   * Sets one contact value to write to the contact.
   */
  public function setContactValue(string $key, mixed $value): void {
    $this->contactValues[$key] = $value;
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
