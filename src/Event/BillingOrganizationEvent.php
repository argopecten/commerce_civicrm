<?php

namespace Drupal\commerce_civicrm\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\profile\Entity\ProfileInterface;

/**
 * Event fired for the company a billing profile names.
 *
 * Dispatched as CommerceCivicrmEvents::BILLING_ORGANIZATION. Subscribers name
 * the company — its name and tax number, read from the site's profile
 * fields — the custom field holding the tax number on the CiviCRM
 * Organization contact, the match keys that find it, the relationship type
 * relating it to the buyer's contact and, when asked, the registered
 * address. What subscribers leave unset is not written: without a company
 * name, tax number, tax-number field and match key there is no company.
 */
class BillingOrganizationEvent extends Event {

  /**
   * The company name; '' when none.
   */
  protected string $organizationName = '';

  /**
   * The tax number as the profile holds it; '' when none.
   */
  protected string $taxNumber = '';

  /**
   * The CiviCRM Contact API4 name of the tax-number custom field.
   */
  protected string $taxNumberField = '';

  /**
   * The prefixes of the tax number that find the Organization contact.
   */
  protected array $matchKeys = [];

  /**
   * The relationship type's name_a_b; '' when none.
   */
  protected string $relationshipType = '';

  /**
   * The registered address as CiviCRM Address API4 values; NULL when none.
   */
  protected ?array $registeredAddress = NULL;

  /**
   * Constructs the event.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $profile
   *   The billing profile.
   * @param bool $registeredAddressWanted
   *   Whether the registered address is asked for: only when the order is
   *   placed.
   */
  public function __construct(
    protected readonly ProfileInterface $profile,
    protected readonly bool $registeredAddressWanted = FALSE,
  ) {}

  /**
   * Gets the billing profile.
   */
  public function getProfile(): ProfileInterface {
    return $this->profile;
  }

  /**
   * Whether the registered address is asked for.
   */
  public function wantsRegisteredAddress(): bool {
    return $this->registeredAddressWanted;
  }

  /**
   * Names the company: its name and tax number.
   */
  public function setCompany(string $organization_name, string $tax_number): void {
    $this->organizationName = trim($organization_name);
    $this->taxNumber = trim($tax_number);
  }

  /**
   * Gets the company name; '' when none.
   */
  public function getOrganizationName(): string {
    return $this->organizationName;
  }

  /**
   * Gets the tax number; '' when none.
   */
  public function getTaxNumber(): string {
    return $this->taxNumber;
  }

  /**
   * Names the custom field holding the tax number on the Organization contact.
   *
   * @param string $field
   *   Its CiviCRM Contact API4 name, 'Group_name.Field_name'.
   */
  public function setTaxNumberField(string $field): void {
    $this->taxNumberField = $field;
  }

  /**
   * Gets the CiviCRM Contact API4 name of the tax-number custom field.
   */
  public function getTaxNumberField(): string {
    return $this->taxNumberField;
  }

  /**
   * Sets the match keys.
   *
   * @param string[] $keys
   *   The prefixes of the tax number: an Organization contact whose tax
   *   number begins with one of them is the company's.
   */
  public function setMatchKeys(array $keys): void {
    $this->matchKeys = array_values(array_filter(array_map('trim', $keys), 'strlen'));
  }

  /**
   * Gets the match keys.
   */
  public function getMatchKeys(): array {
    return $this->matchKeys;
  }

  /**
   * Names the relationship type relating the company to the buyer.
   *
   * @param string $type
   *   The relationship type's name_a_b; the Organization contact is contact
   *   A, the buyer's contact contact B.
   */
  public function setRelationshipType(string $type): void {
    $this->relationshipType = $type;
  }

  /**
   * Gets the relationship type's name_a_b; '' when none.
   */
  public function getRelationshipType(): string {
    return $this->relationshipType;
  }

  /**
   * Sets the registered address, written as the company's Main Address.
   *
   * @param array $values
   *   CiviCRM Address API4 values: 'country_id:name' (the ISO code),
   *   'postal_code', 'city' and 'street_address'.
   */
  public function setRegisteredAddress(array $values): void {
    $this->registeredAddress = $values;
  }

  /**
   * Gets the registered address; NULL when none.
   */
  public function getRegisteredAddress(): ?array {
    return $this->registeredAddress;
  }

  /**
   * Whether the billing profile names a company.
   */
  public function isCompany(): bool {
    return $this->organizationName !== ''
      && $this->taxNumber !== ''
      && $this->taxNumberField !== ''
      && $this->matchKeys;
  }

}
