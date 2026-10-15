<?php

namespace Drupal\commerce_civicrm\Service;

use Drupal\commerce_civicrm\Event\BillingOrganizationEvent;
use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\ContactNamesEvent;
use Drupal\commerce_civicrm\Event\DeliveryDetailsEvent;
use Drupal\commerce_civicrm\Event\OrganizationProfileEvent;
use Drupal\commerce_civicrm\Event\ProfileAddressEvent;
use Drupal\commerce_civicrm\Event\RelationshipsEvent;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\user\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The CiviCRM contact's name and prefix and the customer profiles.
 *
 * Every customer profile records the CiviCRM contact it belongs to in
 * field_civicrm_contact_id: the buyer's for the billing profile and for a
 * delivery profile in the same name (first and last name, prefix ignored);
 * for a delivery name that differs, at order placement, the recipient's own
 * contact, found by name among the buyer's recipients or created.
 *
 * - Towards CiviCRM, names travel only when an order is placed: the billing
 *   profile's first and last name go to the contact it records. A profile
 *   save writes nothing to CiviCRM.
 * - Towards the profiles, an edit of the contact's name reaches every profile
 *   recording the contact.
 * - The prefix is site data: subscribers of the ContactNamesEvent add it.
 *
 * The CiviCRM Address and the address-book profiles: the Address holds the
 * ids of the address-book profiles linked to it (Commerce_Profile.profile_id);
 * an order's profile is linked through the address-book profile Commerce
 * records on it (address_book_profile_id).
 * - Towards CiviCRM, a placed order writes its billing profile as the
 *   contact's live billing address (Billing) and each shipping profile as a
 *   live delivery address (Delivery), the previous ones archived; an
 *   address-book profile edited on the user page writes to the Addresses
 *   linked to it; a deleted profile archives its Address. A checkout save
 *   writes nothing.
 * - Towards the profiles, a CiviCRM Address under Billing or Delivery
 *   created, edited, archived, unarchived or deleted by staff is written to
 *   the address-book profiles linked to it; subscribers of the
 *   ProfileAddressEvent fill site fields from the street line.
 *
 * The WS user account's e-mail and the CiviCRM contact's e-mail record under
 * Billing; every other location type is CiviCRM's own.
 * - Towards CiviCRM, at account creation, at login and when the account's
 *   e-mail changes, the e-mail is put under Billing (billingEmailPlan()), the
 *   earlier Billing record archived to Archive_Billing, and uf_name written.
 * - Towards the account, a Billing record edited, created or moved there by
 *   staff is written to the account after the CiviCRM save commits; an edited
 *   one leaves its earlier e-mail under Archive_Billing. A Billing record
 *   another WS user account or another contact's live record holds, and the
 *   only Billing record moved away or deleted, are refused.
 *
 * The delivery phone and delivery e-mail of a placed order, which site code
 * sets on the DeliveryDetailsEvent: the phone becomes the live delivery phone
 * (Delivery) of the contact its shipment's profile records, the e-mail the
 * live delivery e-mail of the buyer's contact, with the bulk-mail flag; the
 * previous ones are archived to Archive_Delivery. Phones and e-mails under
 * every other location type are CiviCRM's own.
 *
 * The relationships of a placed order, which site code names on the
 * RelationshipsEvent: each shipment's contact other than the buyer's is
 * related to the buyer's contact by the relationship type named for it, and
 * the relationships to end-date get the day the order is placed as their end
 * date (RelationshipUpdater).
 *
 * The company a billing profile names, which site code tells on the
 * BillingOrganizationEvent — its name and tax number — and its CiviCRM
 * Organization contact: found by the tax number's match keys, of several the
 * one last changed; else by name among those without a tax number, when
 * exactly one fits; else created.
 * - Towards CiviCRM, when an order is placed: the company's name and tax
 *   number are written to the Organization contact, the registered address
 *   as its Main Address, and it is related to the buyer's contact; the
 *   billing profile is written as its live billing address instead of the
 *   buyer's, and the address-book profile's id leaves the billing Addresses
 *   of every other contact.
 * - Towards the profiles, an edit of the Organization contact's name or
 *   custom values reaches the address-book profiles linked to its Addresses
 *   under Billing or Archive_Billing; subscribers of the
 *   OrganizationProfileEvent set the company fields.
 *
 * The WS user account of a person CiviCRM knows by e-mail: at account
 * creation and at login, before the WS module civicrm, the account is linked
 * to the contact holding its e-mail as a live record — any location type but
 * Delivery and the archive types, on an Individual that is not trashed —
 * else to one holding it only archived, else to a new contact; Delivery and
 * Archive_Delivery records find or link no one. With the account, its
 * address-book profiles are made from the contact's live Billing and
 * Delivery Addresses.
 *
 * The loop guard ($writing) is set while this service writes on either
 * side, so the hooks fired by those writes return at once.
 */
class ContactSync {

  use StringTranslationTrait;

  /**
   * The customer profile field recording the CiviCRM contact.
   */
  const FIELD = 'field_civicrm_contact_id';

  /**
   * The logger service.
   */
  protected LoggerChannelInterface $logger;

  /**
   * The custom field on the CiviCRM Address holding the linked profile ids.
   */
  const ADDRESS_LINK = 'Commerce_Profile.profile_id';

  /**
   * The profile data key of the CiviCRM Address a renewal's profile records.
   *
   * Set on a renewal's profile brought to a CiviCRM Address that no
   * address-book profile of the customer links; the order-placement
   * write takes it as the profile's Address and removes it.
   */
  const RECORDED_ADDRESS = 'civicrm_address_id';

  /**
   * The role location types and their archive counterparts.
   */
  const ROLE_ARCHIVES = [
    'Billing' => 'Archive_Billing',
    'Delivery' => 'Archive_Delivery',
  ];

  /**
   * The archive location types: the role archives and the one of every other type.
   */
  const ARCHIVE_TYPES = ['Archive_Billing', 'Archive_Delivery', 'Archive'];

  /**
   * The location types whose Addresses the WS writes: the roles and their archives.
   */
  const WS_TYPES = ['Billing', 'Delivery', 'Archive_Billing', 'Archive_Delivery'];

  /**
   * The location types whose e-mail records the account's e-mail never reuses.
   */
  const NOT_REUSED_EMAIL_TYPES = ['Delivery', 'Archive_Delivery'];

  /**
   * The location types of the delivery phones and e-mails the WS writes.
   */
  const DELIVERY_TYPES = ['Delivery', 'Archive_Delivery'];

  /**
   * The location types whose e-mail records find or link no one at login.
   */
  const NOT_KNOWN_EMAIL_TYPES = ['Delivery', 'Archive_Delivery'];

  /**
   * The location type of an Organization contact's registered address.
   */
  const REGISTERED_ADDRESS_TYPE = 'Main';

  /**
   * TRUE while this service writes profiles on CiviCRM's behalf.
   */
  protected bool $writing = FALSE;

  /**
   * Whether the Address link field exists; NULL until looked up.
   */
  protected ?bool $addressLinkReady = NULL;

  /**
   * Addresses as they were before CiviCRM edits or deletes them, by id.
   */
  protected array $addressesBefore = [];

  /**
   * E-mail records as they are before CiviCRM edits them, by id.
   */
  protected array $emailsBefore = [];

  /**
   * E-mail records under Billing written in CiviCRM, handled after the commit.
   *
   * By id: 'contact_id', 'moved_in' (created or moved there) and 'before' (the
   * e-mail it had).
   */
  protected array $emailChangesPending = [];

  /**
   * Contacts whose e-mails a CiviCRM form has checked in this request.
   */
  protected array $emailFormChecked = [];

  /**
   * CiviCRM location type names by id; NULL until looked up.
   */
  protected ?array $locationTypeNames = NULL;

  /**
   * What each CiviCRM custom group extends, by id, as looked up.
   */
  protected array $customGroupExtends = [];

  /**
   * Constructs a ContactSync object.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly EntityFieldManagerInterface $entityFieldManager,
    LoggerChannelFactoryInterface $logger_factory,
    protected readonly CivicrmHelper $civicrmHelper,
    protected readonly ContactUpdater $contactUpdater,
    protected readonly EventDispatcherInterface $eventDispatcher,
    protected readonly RelationshipUpdater $relationshipUpdater,
  ) {
    $this->logger = $logger_factory->get('commerce_civicrm');
  }

  /**
   * Whether this service is writing profiles on CiviCRM's behalf.
   */
  public function isWriting(): bool {
    return $this->writing;
  }

  /**
   * Whether customer profiles carry field_civicrm_contact_id on this site.
   */
  public function isEnabled(): bool {
    $definitions = $this->entityFieldManager->getFieldDefinitions('profile', 'customer');
    return isset($definitions[self::FIELD]);
  }

  /**
   * The CiviCRM contact's first and last name from a profile address.
   *
   * @param array $address
   *   The address item values.
   *
   * @return array
   *   'first_name' and 'last_name', trimmed; '' when missing.
   */
  public static function contactNamesFromAddress(array $address): array {
    return [
      'first_name' => trim((string) ($address['given_name'] ?? '')),
      'last_name' => trim((string) ($address['family_name'] ?? '')),
    ];
  }

  /**
   * Whether two addresses carry the same name.
   *
   * Names are the same when first and last name are, prefix ignored. An
   * address without any name is nobody's.
   */
  public static function sameName(array $address, array $other_address): bool {
    $names = self::contactNamesFromAddress($address);
    if ($names['first_name'] === '' && $names['last_name'] === '') {
      return FALSE;
    }
    return $names === self::contactNamesFromAddress($other_address);
  }

  /**
   * Puts a CiviCRM contact's first and last name onto a profile address.
   *
   * A name the contact lacks leaves the address's name as it is.
   *
   * @param array $address
   *   The address item values.
   * @param array $contact
   *   The contact's 'first_name' and 'last_name'.
   *
   * @return array
   *   The address item values with the contact's names.
   */
  public static function namesOntoAddress(array $address, array $contact): array {
    foreach (['given_name' => 'first_name', 'family_name' => 'last_name'] as $address_key => $contact_key) {
      $value = trim((string) ($contact[$contact_key] ?? ''));
      if ($value !== '') {
        $address[$address_key] = $value;
      }
    }
    return $address;
  }

  /**
   * The CiviCRM Address values of a profile address.
   *
   * @param array $address
   *   The address item values.
   *
   * @return array
   *   Address API4 values, trimmed: 'country_id:name' (the ISO code),
   *   'postal_code', 'city' and 'street_address'.
   */
  public static function crmAddressFromProfileAddress(array $address): array {
    return [
      'country_id:name' => strtoupper(trim((string) ($address['country_code'] ?? ''))),
      'postal_code' => trim((string) ($address['postal_code'] ?? '')),
      'city' => trim((string) ($address['locality'] ?? '')),
      'street_address' => trim((string) ($address['address_line1'] ?? '')),
    ];
  }

  /**
   * Puts a CiviCRM Address's fields onto a profile address.
   *
   * Country, postal code, locality and street line come from the Address; a
   * country the Address lacks leaves the profile's. The names and every
   * other part of the profile address stay.
   *
   * @param array $address
   *   The address item values.
   * @param array $crm_address
   *   Address API4 values as crmAddressFromProfileAddress() gives them.
   *
   * @return array
   *   The address item values with the Address's fields.
   */
  public static function crmAddressOntoProfileAddress(array $address, array $crm_address): array {
    $country = strtoupper(trim((string) ($crm_address['country_id:name'] ?? '')));
    if ($country !== '') {
      $address['country_code'] = $country;
    }
    $address['postal_code'] = trim((string) ($crm_address['postal_code'] ?? ''));
    $address['locality'] = trim((string) ($crm_address['city'] ?? ''));
    $address['address_line1'] = trim((string) ($crm_address['street_address'] ?? ''));
    return $address;
  }

  /**
   * Whether two sets of CiviCRM Address values carry the same address.
   *
   * Country, postal code, locality and street line are compared, letter case
   * and surrounding or repeated spaces aside.
   */
  public static function sameAddress(array $values, array $other_values): bool {
    foreach (['country_id:name', 'postal_code', 'city', 'street_address'] as $key) {
      if (self::normalisedAddressPart($values[$key] ?? '') !== self::normalisedAddressPart($other_values[$key] ?? '')) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether a set of CiviCRM Address values holds no address at all.
   */
  public static function isEmptyAddress(array $values): bool {
    foreach (['postal_code', 'city', 'street_address'] as $key) {
      if (self::normalisedAddressPart($values[$key] ?? '') !== '') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * The profile ids a CiviCRM Address's profile_id field holds.
   *
   * @param mixed $value
   *   The field's API4 value: an array of ids, one id, or empty.
   *
   * @return int[]
   *   The ids, unique, in their order.
   */
  public static function linkedIds(mixed $value): array {
    if ($value === NULL || $value === '' || $value === []) {
      return [];
    }
    return array_values(array_unique(array_filter(array_map('intval', (array) $value))));
  }

  /**
   * One part of an address as it is compared.
   */
  protected static function normalisedAddressPart(mixed $value): string {
    return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $value)));
  }

  /**
   * An e-mail as it is compared and written to CiviCRM.
   *
   * CiviCRM stores every e-mail in lower case; the WS keeps the case entered.
   */
  public static function normalisedEmail(?string $email): string {
    return mb_strtolower(trim((string) $email));
  }

  /**
   * Whether two e-mails are the same, letter case and surrounding spaces aside.
   */
  public static function sameEmail(?string $email, ?string $other_email): bool {
    return self::normalisedEmail($email) === self::normalisedEmail($other_email);
  }

  /**
   * The writes that make an e-mail the contact's e-mail record under Billing.
   *
   * The record used is $target_id when given; otherwise a record of the
   * e-mail the contact already holds — under any location type but Delivery
   * and Archive_Delivery, an archived one included; one under Billing first,
   * then the primary, then the oldest — or a new one. Every other record under
   * Billing is archived to Archive_Billing, its primary and bulk-mail flags
   * cleared; the record used keeps its own flags and takes those of the
   * archived records. The contact's other records are left alone.
   *
   * @param array $records
   *   The contact's e-mail records, each with 'id', 'email',
   *   'location_type_id:name', 'is_primary' and 'is_bulkmail'.
   * @param string $email
   *   The e-mail to put under Billing.
   * @param int|null $target_id
   *   The record to use, when it is already known.
   *
   * @return array
   *   'target': the id of the record to update, NULL to create one; 'values':
   *   the API4 values to write on it, empty when it needs no change;
   *   'archive': the ids of the records to archive.
   */
  public static function billingEmailPlan(array $records, string $email, ?int $target_id = NULL): array {
    $target = NULL;
    if ($target_id !== NULL) {
      foreach ($records as $record) {
        if ((int) $record['id'] === $target_id) {
          $target = $record;
        }
      }
    }
    else {
      $candidates = array_filter($records, fn (array $record): bool => self::sameEmail($record['email'] ?? '', $email)
        && !in_array($record['location_type_id:name'] ?? '', self::NOT_REUSED_EMAIL_TYPES, TRUE));
      $rank = fn (array $record): array => [
        ($record['location_type_id:name'] ?? '') === 'Billing' ? 0 : 1,
        empty($record['is_primary']) ? 1 : 0,
        (int) $record['id'],
      ];
      usort($candidates, fn (array $a, array $b): int => $rank($a) <=> $rank($b));
      $target = $candidates[0] ?? NULL;
    }

    $earlier = array_filter($records, fn (array $record): bool => ($record['location_type_id:name'] ?? '') === 'Billing'
      && (!$target || (int) $record['id'] !== (int) $target['id']));
    $primary = $bulkmail = FALSE;
    foreach ($earlier as $record) {
      $primary = $primary || !empty($record['is_primary']);
      $bulkmail = $bulkmail || !empty($record['is_bulkmail']);
    }

    $values = [];
    if (!$target) {
      $values = ['email' => self::normalisedEmail($email), 'location_type_id:name' => 'Billing'];
    }
    elseif (($target['location_type_id:name'] ?? '') !== 'Billing') {
      $values['location_type_id:name'] = 'Billing';
    }
    if ($primary && empty($target['is_primary'])) {
      $values['is_primary'] = TRUE;
    }
    if ($bulkmail && empty($target['is_bulkmail'])) {
      $values['is_bulkmail'] = TRUE;
    }
    return [
      'target' => $target ? (int) $target['id'] : NULL,
      'values' => $values,
      'archive' => array_values(array_map(fn (array $record): int => (int) $record['id'], $earlier)),
    ];
  }

  /**
   * Sorts the CiviCRM contacts holding an e-mail, for the login.
   *
   * Only Individuals that are not trashed count, and no record under Delivery
   * or Archive_Delivery. A live record is one under any other location type
   * but the archive types.
   *
   * @param array $records
   *   The e-mail records of one e-mail, each with 'contact_id',
   *   'location_type_id:name', 'is_primary', 'contact_id.contact_type',
   *   'contact_id.is_deleted' and 'has_account' (the contact has a
   *   civicrm_uf_match row).
   *
   * @return array
   *   Lists of contact ids: 'live', the contacts without a WS user account
   *   holding it as a live record; 'primary_billing', those of them holding it
   *   as their primary record under Billing; 'live_with_account', the contacts
   *   with a WS user account holding it as a live record; 'archived', the
   *   contacts without a WS user account holding it only archived.
   */
  public static function emailHolders(array $records): array {
    $live = $primary_billing = $with_account = $archived = [];
    foreach ($records as $record) {
      $type = $record['location_type_id:name'] ?? '';
      if (($record['contact_id.contact_type'] ?? '') !== 'Individual'
        || !empty($record['contact_id.is_deleted'])
        || in_array($type, self::NOT_KNOWN_EMAIL_TYPES, TRUE)) {
        continue;
      }
      $contact_id = (int) $record['contact_id'];
      $has_account = !empty($record['has_account']);
      if (in_array($type, self::ARCHIVE_TYPES, TRUE)) {
        if (!$has_account) {
          $archived[$contact_id] = $contact_id;
        }
      }
      elseif ($has_account) {
        $with_account[$contact_id] = $contact_id;
      }
      else {
        $live[$contact_id] = $contact_id;
        if ($type === 'Billing' && !empty($record['is_primary'])) {
          $primary_billing[$contact_id] = $contact_id;
        }
      }
    }
    return [
      'live' => array_values($live),
      'primary_billing' => array_values($primary_billing),
      'live_with_account' => array_values($with_account),
      'archived' => array_values(array_diff_key($archived, $live)),
    ];
  }

  /**
   * The CiviCRM contact a new WS user account is linked to.
   *
   * The one contact without a WS user account holding the e-mail as a live
   * record; of several, the one holding it as its primary record under
   * Billing. None holding it live: the one holding it only archived
   * (CCI-207). Otherwise, and when none or more than one of several holds it
   * as its primary record under Billing, a new contact.
   *
   * @param array $holders
   *   The lists of emailHolders().
   *
   * @return int|null
   *   The contact id; NULL for a new contact.
   */
  public static function accountContactChoice(array $holders): ?int {
    $live = $holders['live'] ?? [];
    if (count($live) === 1) {
      return (int) reset($live);
    }
    if ($live) {
      $primary_billing = $holders['primary_billing'] ?? [];
      return count($primary_billing) === 1 ? (int) reset($primary_billing) : NULL;
    }
    $archived = $holders['archived'] ?? [];
    return count($archived) === 1 ? (int) reset($archived) : NULL;
  }

  /**
   * The Address a new WS user account's profile is made from, of one role.
   *
   * @param array $addresses
   *   The contact's live Addresses under one role type, each with 'id' and
   *   'is_primary'.
   *
   * @return array|null
   *   The primary Address, else the newest; NULL when there is none.
   */
  public static function accountAddressChoice(array $addresses): ?array {
    $chosen = NULL;
    foreach ($addresses as $address) {
      if (!empty($address['is_primary'])) {
        return $address;
      }
      if ($chosen === NULL || (int) $address['id'] > (int) $chosen['id']) {
        $chosen = $address;
      }
    }
    return $chosen;
  }

  /**
   * The address-book profile of a user account among those an Address links.
   *
   * @param int[] $linked_ids
   *   The profile ids the Address's profile_id holds, in their order.
   * @param array $owners
   *   The owner's user id of each of those profiles that exists, by profile
   *   id.
   * @param int $uid
   *   The user account's id.
   *
   * @return int|null
   *   The first linked profile the user account owns; NULL when none does.
   */
  public static function addressBookEntryChoice(array $linked_ids, array $owners, int $uid): ?int {
    foreach ($linked_ids as $profile_id) {
      if (isset($owners[$profile_id]) && (int) $owners[$profile_id] === $uid) {
        return (int) $profile_id;
      }
    }
    return NULL;
  }

  /**
   * The Address with a profile's content, of a role or its archive.
   *
   * @param array $addresses
   *   The contact's Addresses under the role type and its archive
   *   counterpart, each with 'id', 'location_type_id:name' and the values
   *   sameAddress() compares.
   * @param array $values
   *   The profile's Address values (crmAddressFromProfileAddress()).
   * @param string $type
   *   The role type.
   *
   * @return int|null
   *   The Address id: one under the role type first, then the newest; NULL
   *   when none has the content.
   */
  public static function sameContentChoice(array $addresses, array $values, string $type): ?int {
    $chosen = NULL;
    foreach ($addresses as $address) {
      if (!self::sameAddress($address, $values)) {
        continue;
      }
      $live = ($address['location_type_id:name'] ?? '') === $type;
      $chosen_live = $chosen !== NULL && ($chosen['location_type_id:name'] ?? '') === $type;
      if ($chosen === NULL || ($live && !$chosen_live) || ($live === $chosen_live && (int) $address['id'] > (int) $chosen['id'])) {
        $chosen = $address;
      }
    }
    return $chosen === NULL ? NULL : (int) $chosen['id'];
  }

  /**
   * A phone number's digits, by which phone numbers are compared.
   */
  public static function phoneDigits(?string $phone): string {
    return (string) preg_replace('/\D+/', '', (string) $phone);
  }

  /**
   * Whether two phone numbers are the same: the same digits, the rest aside.
   */
  public static function samePhone(?string $phone, ?string $other_phone): bool {
    $digits = self::phoneDigits($phone);
    return $digits !== '' && $digits === self::phoneDigits($other_phone);
  }

  /**
   * The writes that make a phone number the contact's live delivery phone.
   *
   * The record used is one of the number already under Delivery or
   * Archive_Delivery — the live one first, then the primary, then the oldest
   * — or a new one under Delivery; a record of the number under any other
   * location type is not the WS's and takes no part. No phone type is
   * written. Every other record under Delivery is archived to
   * Archive_Delivery; when one of them is the contact's primary phone, the
   * record used takes the primary flag.
   *
   * @param array $records
   *   The contact's phone records under Delivery and Archive_Delivery, each
   *   with 'id', 'phone', 'location_type_id:name' and 'is_primary'.
   * @param string $phone
   *   The phone number as the customer entered it.
   *
   * @return array
   *   'target': the id of the record to update, NULL to create one; 'values':
   *   the API4 values to write on it, empty when it needs no change;
   *   'archive': the ids of the records to archive.
   */
  public static function deliveryPhonePlan(array $records, string $phone): array {
    $target = self::deliveryTarget($records, fn (array $record): bool => self::samePhone($record['phone'] ?? '', $phone));
    return self::deliveryPlan($records, $target, ['phone' => trim($phone)]);
  }

  /**
   * The writes that make an e-mail the contact's live delivery e-mail.
   *
   * As deliveryPhonePlan(), the e-mail compared letter case aside; the record
   * used carries the bulk-mail flag.
   *
   * @param array $records
   *   The contact's e-mail records under Delivery and Archive_Delivery, each
   *   with 'id', 'email', 'location_type_id:name', 'is_primary' and
   *   'is_bulkmail'.
   * @param string $email
   *   The delivery e-mail.
   *
   * @return array
   *   As deliveryPhonePlan() returns it.
   */
  public static function deliveryEmailPlan(array $records, string $email): array {
    $target = self::deliveryTarget($records, fn (array $record): bool => self::sameEmail($record['email'] ?? '', $email));
    $plan = self::deliveryPlan($records, $target, ['email' => self::normalisedEmail($email)]);
    if (empty($target['is_bulkmail'])) {
      $plan['values']['is_bulkmail'] = TRUE;
    }
    return $plan;
  }

  /**
   * The record under Delivery or Archive_Delivery to reuse, NULL when none.
   *
   * @param array $records
   *   The contact's phone or e-mail records.
   * @param callable $same
   *   Whether a record holds the value written.
   */
  protected static function deliveryTarget(array $records, callable $same): ?array {
    $candidates = array_filter($records, fn (array $record): bool => in_array($record['location_type_id:name'] ?? '', self::DELIVERY_TYPES, TRUE)
      && $same($record));
    $rank = fn (array $record): array => [
      ($record['location_type_id:name'] ?? '') === 'Delivery' ? 0 : 1,
      empty($record['is_primary']) ? 1 : 0,
      (int) $record['id'],
    ];
    usort($candidates, fn (array $a, array $b): int => $rank($a) <=> $rank($b));
    return $candidates[0] ?? NULL;
  }

  /**
   * The writes that make a record the contact's live one under Delivery.
   *
   * @param array $records
   *   The contact's phone or e-mail records.
   * @param array|null $target
   *   The record to use; NULL to create one.
   * @param array $new_values
   *   The value of a record to create: 'phone' or 'email'.
   */
  protected static function deliveryPlan(array $records, ?array $target, array $new_values): array {
    $earlier = array_filter($records, fn (array $record): bool => ($record['location_type_id:name'] ?? '') === 'Delivery'
      && (!$target || (int) $record['id'] !== (int) $target['id']));
    $primary = FALSE;
    foreach ($earlier as $record) {
      $primary = $primary || !empty($record['is_primary']);
    }

    $values = [];
    if (!$target) {
      $values = $new_values + ['location_type_id:name' => 'Delivery'];
    }
    elseif (($target['location_type_id:name'] ?? '') !== 'Delivery') {
      $values['location_type_id:name'] = 'Delivery';
    }
    if ($primary && empty($target['is_primary'])) {
      $values['is_primary'] = TRUE;
    }
    return [
      'target' => $target ? (int) $target['id'] : NULL,
      'values' => $values,
      'archive' => array_values(array_map(fn (array $record): int => (int) $record['id'], $earlier)),
    ];
  }

  /**
   * The contact of the buyer's recipient with a delivery address's name.
   *
   * Names are the same when first and last name are; the prefix lives outside
   * the address item (field_name_prefix) and takes no part. Only the buyer's
   * own recipients count: another buyer's never matches.
   *
   * @param array $address
   *   The delivery profile's address item values.
   * @param int $buyer_uid
   *   The user id of the order's customer.
   * @param array $recipients
   *   The recipients to search, in order of preference, each with 'buyer'
   *   (the user id of the customer it belongs to), 'contact_id' and
   *   'address' (address item values).
   *
   * @return int|null
   *   The first matching recipient's contact id; NULL when none matches.
   */
  public static function matchRecipient(array $address, int $buyer_uid, array $recipients): ?int {
    foreach ($recipients as $recipient) {
      if ((int) $recipient['buyer'] === $buyer_uid && self::sameName($address, $recipient['address'])) {
        return (int) $recipient['contact_id'];
      }
    }
    return NULL;
  }

  /**
   * The CiviCRM Organization contact a company purchase uses.
   *
   * By tax number first: of the contacts whose tax number begins with a
   * match key — letter case and surrounding spaces aside — the one last
   * changed (modified_date), on equal dates the oldest. Else by name: of the
   * contacts without a tax number whose name is the company's — letter case
   * and repeated spaces aside — the one, when exactly one fits: contacts
   * sharing only a name can be different companies.
   *
   * @param array $by_tax_number
   *   The Organization contacts found by tax number, each with 'id',
   *   'modified_date' and 'tax_number'.
   * @param array $by_name
   *   The Organization contacts found by name, each with 'id',
   *   'organization_name' and 'tax_number'.
   * @param string[] $match_keys
   *   The prefixes of the company's tax number.
   * @param string $name
   *   The company name.
   *
   * @return int|null
   *   The contact id; NULL when none fits, for a new contact.
   */
  public static function organizationChoice(array $by_tax_number, array $by_name, array $match_keys, string $name): ?int {
    $keys = array_filter(array_map(fn ($key): string => mb_strtoupper(trim((string) $key)), $match_keys), 'strlen');
    $fitting = array_values(array_filter($by_tax_number, function (array $row) use ($keys): bool {
      $tax_number = mb_strtoupper(trim((string) ($row['tax_number'] ?? '')));
      foreach ($keys as $key) {
        if (str_starts_with($tax_number, $key)) {
          return TRUE;
        }
      }
      return FALSE;
    }));
    if ($fitting) {
      usort($fitting, fn (array $a, array $b): int => [(string) ($b['modified_date'] ?? ''), (int) $a['id']] <=> [(string) ($a['modified_date'] ?? ''), (int) $b['id']]);
      return (int) $fitting[0]['id'];
    }

    $name = self::normalisedAddressPart($name);
    $named = [];
    foreach ($by_name as $row) {
      if ($name !== '' && trim((string) ($row['tax_number'] ?? '')) === '' && self::normalisedAddressPart($row['organization_name'] ?? '') === $name) {
        $named[(int) $row['id']] = (int) $row['id'];
      }
    }
    return count($named) === 1 ? reset($named) : NULL;
  }

  /**
   * Records on a delivery profile the contact the name check gives it.
   *
   * The buyer's contact (the order customer's UFMatch) when the profile's
   * first and last name equal the order's billing profile's, prefix ignored;
   * none otherwise. The profile is not saved.
   *
   * @return bool
   *   TRUE when the recorded contact changed.
   */
  public function recordDeliveryContact(ProfileInterface $delivery_profile, OrderInterface $order): bool {
    if (!$this->isEnabled() || !$delivery_profile->hasField(self::FIELD)) {
      return FALSE;
    }
    $contact_id = $this->deliveryContactId($delivery_profile, $order->getBillingProfile(), $this->buyerContactId($order));
    return $this->setRecordedContact($delivery_profile, $contact_id);
  }

  /**
   * Records the contacts on a placed order's profiles and writes the names.
   *
   * Runs on commerce_order.place.pre_transition. The billing profile records
   * the buyer's contact; each shipment's shipping profile records it when its
   * name equals the billing name, otherwise the recipient's own contact (see
   * recipientContactId()); the address-book profile named in a profile's
   * data (address_book_profile_id) records the same while it is still a copy
   * of that profile. The profiles are saved, then the billing profile's names
   * are written to the buyer's contact, then the order's delivery phone and
   * delivery e-mail (writeDeliveryDetails()), then its relationships
   * (writeRelationships()), then the company the billing profile names
   * (writeBillingOrganization()).
   */
  public function recordOrderContacts(OrderInterface $order): void {
    if (!$this->isEnabled()) {
      return;
    }
    $billing_profile = $order->getBillingProfile();
    if (!$billing_profile instanceof ProfileInterface || !$billing_profile->hasField(self::FIELD)) {
      return;
    }

    try {
      $contact_id = $this->buyerContactId($order);

      if ($this->setRecordedContact($billing_profile, $contact_id)) {
        $billing_profile->save();
      }
      $this->recordOnAddressBookCopy($billing_profile);

      $shipments = [];
      if ($order->hasField('shipments')) {
        $recipients = NULL;
        foreach ($order->get('shipments')->referencedEntities() as $shipment) {
          $shipping_profile = $shipment->getShippingProfile();
          if (!$shipping_profile instanceof ProfileInterface || !$shipping_profile->hasField(self::FIELD)) {
            continue;
          }
          $delivery_contact_id = $this->deliveryContactId($shipping_profile, $billing_profile, $contact_id);
          if (!$delivery_contact_id && $contact_id) {
            // A delivery name that differs from the billing name.
            $recipients ??= $this->buyerRecipients($order, $contact_id);
            $delivery_contact_id = $this->recipientContactId($shipping_profile, (int) $order->getCustomerId(), $recipients);
          }
          if ($this->setRecordedContact($shipping_profile, $delivery_contact_id)) {
            $shipping_profile->save();
          }
          $this->recordOnAddressBookCopy($shipping_profile);
          $shipments[] = ['shipment' => $shipment, 'profile' => $shipping_profile, 'contact_id' => $delivery_contact_id];
        }
      }

      if ($contact_id) {
        $this->writeNamesToCrm($billing_profile, $contact_id);
      }
      $this->writeDeliveryDetails($order, $shipments, $contact_id);
      $this->writeRelationships($order, $shipments, $contact_id);
      $this->writeBillingOrganization($billing_profile, $contact_id);
    }
    catch (\Exception $e) {
      $this->logger->error('Recording the CiviCRM contact on the profiles of order @order failed: @error', [
        '@order' => $order->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Writes a profile's first and last name to a CiviCRM contact.
   *
   * Dispatches CommerceCivicrmEvents::CONTACT_NAMES_TO_CRM first, so site code
   * can add the prefix. A name the profile lacks is not written. Runs without
   * the loop guard: the CiviCRM hook then passes the names on to every
   * profile recording the contact.
   */
  public function writeNamesToCrm(ProfileInterface $profile, int $contact_id): void {
    $values = array_filter(self::contactNamesFromAddress($this->addressOf($profile)), 'strlen');
    if (!$values) {
      return;
    }
    $event = new ContactNamesEvent($profile, $contact_id, $values);
    $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::CONTACT_NAMES_TO_CRM);

    if (!$this->civicrmHelper->initialize()) {
      return;
    }
    try {
      \Civi\Api4\Contact::update(FALSE)
        ->addWhere('id', '=', $contact_id)
        ->setValues($event->getContactValues())
        ->execute();
    }
    catch (\CRM_Core_Exception $e) {
      $this->logger->error('Writing the names of profile @profile to CiviCRM contact @contact failed: @error', [
        '@profile' => $profile->id(),
        '@contact' => $contact_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Writes a placed order's delivery phone and delivery e-mail to CiviCRM.
   *
   * Dispatches CommerceCivicrmEvents::DELIVERY_DETAILS_TO_CRM, on which site
   * code sets the phone per shipment and the delivery e-mail. Each phone
   * becomes the live delivery phone of the contact its shipment's profile
   * records, once per contact; a shipment whose profile records no contact
   * gets none. The e-mail becomes the live delivery e-mail of the buyer's
   * contact. A phone without digits, or an empty e-mail, writes nothing.
   * Runs under the loop guard.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order being placed.
   * @param array $shipments
   *   The order's shipments, as DeliveryDetailsEvent takes them.
   * @param int|null $buyer_contact_id
   *   The CiviCRM contact of the order's customer.
   */
  protected function writeDeliveryDetails(OrderInterface $order, array $shipments, ?int $buyer_contact_id): void {
    $event = new DeliveryDetailsEvent($order, $shipments, $buyer_contact_id);
    $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::DELIVERY_DETAILS_TO_CRM);

    $phones = [];
    foreach ($event->getPhones() as $delta => $phone) {
      $contact_id = $shipments[$delta]['contact_id'] ?? NULL;
      if ($contact_id && self::phoneDigits($phone) !== '' && !isset($phones[$contact_id])) {
        $phones[$contact_id] = $phone;
      }
    }
    $email = $buyer_contact_id ? self::normalisedEmail($event->getDeliveryEmail()) : '';
    if ((!$phones && $email === '') || !$this->civicrmHelper->initialize()) {
      return;
    }

    $this->asWriter(function () use ($order, $phones, $email, $buyer_contact_id): void {
      foreach ($phones as $contact_id => $phone) {
        try {
          $records = \Civi\Api4\Phone::get(FALSE)
            ->addSelect('id', 'phone', 'location_type_id:name', 'is_primary')
            ->addWhere('contact_id', '=', $contact_id)
            ->addWhere('location_type_id:name', 'IN', self::DELIVERY_TYPES)
            ->addOrderBy('id')
            ->execute()
            ->getArrayCopy();
          $this->applyDeliveryPlan(\Civi\Api4\Phone::class, $contact_id, self::deliveryPhonePlan($records, $phone), []);
        }
        catch (\Exception $e) {
          $this->logger->error('Writing the delivery phone of order @order to CiviCRM contact @contact failed: @error', [
            '@order' => $order->id(),
            '@contact' => $contact_id,
            '@error' => $e->getMessage(),
          ]);
        }
      }
      if ($email !== '') {
        try {
          $records = $this->emailQuery()
            ->addWhere('contact_id', '=', $buyer_contact_id)
            ->addWhere('location_type_id:name', 'IN', self::DELIVERY_TYPES)
            ->addOrderBy('id')
            ->execute()
            ->getArrayCopy();
          $this->applyDeliveryPlan(\Civi\Api4\Email::class, $buyer_contact_id, self::deliveryEmailPlan($records, $email), ['is_bulkmail' => FALSE]);
        }
        catch (\Exception $e) {
          $this->logger->error('Writing the delivery e-mail of order @order to CiviCRM contact @contact failed: @error', [
            '@order' => $order->id(),
            '@contact' => $buyer_contact_id,
            '@error' => $e->getMessage(),
          ]);
        }
      }
    });
  }

  /**
   * Writes a placed order's relationships to CiviCRM.
   *
   * Dispatches CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM, on which site code
   * names the relationship type per shipment and the relationships to
   * end-date. Each shipment's contact other than the buyer's is related to the
   * buyer's contact by the type named for it, the buyer's as contact A; each
   * relationship to end-date gets the day the order is placed as its end date.
   * Runs under the loop guard.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order being placed.
   * @param array $shipments
   *   The order's shipments, as RelationshipsEvent takes them.
   * @param int|null $buyer_contact_id
   *   The CiviCRM contact of the order's customer.
   */
  protected function writeRelationships(OrderInterface $order, array $shipments, ?int $buyer_contact_id): void {
    if (!$buyer_contact_id) {
      return;
    }
    $event = new RelationshipsEvent($order, $shipments, $buyer_contact_id);
    $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM);

    $relate = [];
    foreach ($event->getRelationshipTypes() as $delta => $type) {
      $contact_id = $shipments[$delta]['contact_id'] ?? NULL;
      if ($contact_id && $contact_id !== $buyer_contact_id) {
        $relate[] = [$type, $buyer_contact_id, $contact_id];
      }
    }
    $end = [];
    foreach ($event->getRelationshipsToEnd() as [$type, $contact_id]) {
      $end[] = [$type, $buyer_contact_id, $contact_id];
    }
    if (!$relate && !$end) {
      return;
    }
    $this->asWriter(fn () => $this->relationshipUpdater->write($relate, $end, date('Y-m-d')));
  }

  /**
   * The company a billing profile names, as site code tells it.
   *
   * Dispatches CommerceCivicrmEvents::BILLING_ORGANIZATION for the profile.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $profile
   *   The billing profile.
   * @param bool $registered_address
   *   Whether to ask for the registered address: only when the order is
   *   placed.
   *
   * @return \Drupal\commerce_civicrm\Event\BillingOrganizationEvent
   *   The event, as its subscribers left it.
   */
  public function billingOrganization(ProfileInterface $profile, bool $registered_address = FALSE): BillingOrganizationEvent {
    $event = new BillingOrganizationEvent($profile, $registered_address);
    $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::BILLING_ORGANIZATION);
    return $event;
  }

  /**
   * The CiviCRM Organization contact of a billing profile's company.
   *
   * Found by the match keys only — organizationChoice() among the
   * Organization contacts whose tax number begins with one of them — and
   * never created.
   *
   * @param \Drupal\commerce_civicrm\Event\BillingOrganizationEvent $event
   *   The event dispatched for the billing profile (billingOrganization()).
   *
   * @return int|null
   *   The contact id; NULL when the profile names no company, or CiviCRM
   *   holds no Organization contact with its tax number.
   *
   * @throws \CRM_Core_Exception
   *   When CiviCRM refuses the query.
   */
  public function resolveOrganization(BillingOrganizationEvent $event): ?int {
    if (!$event->isCompany() || !$this->civicrmHelper->initialize()) {
      return NULL;
    }
    return self::organizationChoice($this->organizationsByTaxNumber($event), [], $event->getMatchKeys(), $event->getOrganizationName());
  }

  /**
   * Writes the company a placed order's billing profile names to CiviCRM.
   *
   * Dispatches CommerceCivicrmEvents::BILLING_ORGANIZATION, asking for the
   * registered address. For a company: the Organization contact
   * resolveOrganization() finds, else the one organizationChoice() finds by
   * name, takes the company's name and tax number where they differ; none
   * found, one is created with them. The registered address becomes its Main
   * Address, and it is related to the buyer's contact by the relationship
   * type named, the Organization contact as contact A. Nothing without the
   * buyer's contact.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $billing_profile
   *   The order's billing profile.
   * @param int|null $buyer_contact_id
   *   The CiviCRM contact of the order's customer.
   */
  protected function writeBillingOrganization(ProfileInterface $billing_profile, ?int $buyer_contact_id): void {
    if (!$buyer_contact_id) {
      return;
    }
    $event = $this->billingOrganization($billing_profile, TRUE);
    if (!$event->isCompany() || !$this->civicrmHelper->initialize()) {
      return;
    }
    try {
      $contact_id = $this->resolveOrganization($event)
        ?? self::organizationChoice([], $this->organizationsByName($event), $event->getMatchKeys(), $event->getOrganizationName());
      if ($contact_id) {
        $this->writeCompanyToOrganization($contact_id, $event);
      }
      else {
        $contact_id = $this->createOrganization($event);
      }

      $registered = array_intersect_key($event->getRegisteredAddress() ?? [], array_flip(['country_id:name', 'postal_code', 'city', 'street_address']));
      $type = $event->getRelationshipType();
      $this->asWriter(function () use ($contact_id, $registered, $type, $buyer_contact_id): void {
        if (!self::isEmptyAddress($registered)) {
          $this->writeMainAddress($contact_id, $registered);
        }
        if ($type !== '') {
          $this->relationshipUpdater->relate($contact_id, $buyer_contact_id, $type);
        }
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Writing the company of billing profile @profile to CiviCRM failed: @error', [
        '@profile' => $billing_profile->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Writes a company's name and tax number to its Organization contact.
   *
   * Only what differs is written. Without the loop guard, as the names of
   * writeNamesToCrm(): the CiviCRM hooks pass the change on to the
   * address-book profiles linked to the contact's billing Addresses
   * (pushOrganizationToProfiles()).
   */
  protected function writeCompanyToOrganization(int $contact_id, BillingOrganizationEvent $event): void {
    $field = $event->getTaxNumberField();
    $contact = \Civi\Api4\Contact::get(FALSE)
      ->addSelect('organization_name', $field)
      ->addWhere('id', '=', $contact_id)
      ->execute()
      ->first() ?? [];
    $values = [];
    if (trim((string) ($contact['organization_name'] ?? '')) !== $event->getOrganizationName()) {
      $values['organization_name'] = $event->getOrganizationName();
    }
    if (trim((string) ($contact[$field] ?? '')) !== $event->getTaxNumber()) {
      $values[$field] = $event->getTaxNumber();
    }
    if ($values) {
      \Civi\Api4\Contact::update(FALSE)
        ->addWhere('id', '=', $contact_id)
        ->setValues($values)
        ->execute();
    }
  }

  /**
   * Creates a company's Organization contact, with its name and tax number.
   *
   * @return int
   *   The new contact's id.
   */
  protected function createOrganization(BillingOrganizationEvent $event): int {
    $contact_id = 0;
    $this->asWriter(function () use ($event, &$contact_id): void {
      $contact_id = (int) \Civi\Api4\Contact::create(FALSE)
        ->setValues([
          'contact_type' => 'Organization',
          'organization_name' => $event->getOrganizationName(),
          $event->getTaxNumberField() => $event->getTaxNumber(),
        ])
        ->execute()
        ->first()['id'];
    });
    return $contact_id;
  }

  /**
   * Writes a registered address as the contact's Main Address.
   *
   * The contact's Main Address with the lowest id takes it, unless it holds
   * it already; the contact without one, a Main Address is created — on a
   * contact without Addresses the first, which CiviCRM makes primary. The
   * contact's other Main Addresses are left as they are.
   *
   * @param int $contact_id
   *   The Organization contact.
   * @param array $values
   *   Address API4 values as crmAddressFromProfileAddress() gives them.
   */
  protected function writeMainAddress(int $contact_id, array $values): void {
    $main = \Civi\Api4\Address::get(FALSE)
      ->addSelect('id', 'street_address', 'city', 'postal_code', 'country_id:name')
      ->addWhere('contact_id', '=', $contact_id)
      ->addWhere('location_type_id:name', '=', self::REGISTERED_ADDRESS_TYPE)
      ->addOrderBy('id')
      ->setLimit(1)
      ->execute()
      ->first();
    if (!$main) {
      \Civi\Api4\Address::create(FALSE)
        ->setValues(self::crmWriteValues($values) + [
          'contact_id' => $contact_id,
          'location_type_id:name' => self::REGISTERED_ADDRESS_TYPE,
        ])
        ->execute();
    }
    elseif (!self::sameAddress($main, $values)) {
      \Civi\Api4\Address::update(FALSE)
        ->addWhere('id', '=', $main['id'])
        ->setValues(self::crmWriteValues($values))
        ->execute();
    }
  }

  /**
   * The Organization contacts whose tax number begins with a match key.
   *
   * @return array
   *   The contacts, as organizationChoice() takes them.
   */
  protected function organizationsByTaxNumber(BillingOrganizationEvent $event): array {
    $field = $event->getTaxNumberField();
    $clauses = array_map(fn (string $key): array => [$field, 'LIKE', $key . '%'], $event->getMatchKeys());
    $rows = \Civi\Api4\Contact::get(FALSE)
      ->addSelect('id', 'modified_date', 'organization_name', $field)
      ->addWhere('contact_type', '=', 'Organization')
      ->addClause('OR', ...$clauses)
      ->execute();
    return self::organizationRows($rows, $field);
  }

  /**
   * The Organization contacts without a tax number with the company's name.
   *
   * @return array
   *   The contacts, as organizationChoice() takes them.
   */
  protected function organizationsByName(BillingOrganizationEvent $event): array {
    $field = $event->getTaxNumberField();
    $rows = \Civi\Api4\Contact::get(FALSE)
      ->addSelect('id', 'modified_date', 'organization_name', $field)
      ->addWhere('contact_type', '=', 'Organization')
      ->addWhere('organization_name', '=', $event->getOrganizationName())
      ->addWhere($field, 'IS EMPTY')
      ->execute();
    return self::organizationRows($rows, $field);
  }

  /**
   * Contact API4 rows as organizationChoice() takes them.
   *
   * @param iterable $rows
   *   The rows, with 'id', 'modified_date', 'organization_name' and the
   *   tax-number field.
   * @param string $field
   *   The tax-number field's API4 name.
   */
  protected static function organizationRows(iterable $rows, string $field): array {
    $organizations = [];
    foreach ($rows as $row) {
      $organizations[] = [
        'id' => (int) $row['id'],
        'modified_date' => (string) ($row['modified_date'] ?? ''),
        'organization_name' => (string) ($row['organization_name'] ?? ''),
        'tax_number' => (string) ($row[$field] ?? ''),
      ];
    }
    return $organizations;
  }

  /**
   * Writes an Organization contact's values to its address-book profiles.
   *
   * Called by hook_civicrm_post() on an Organization edit and by
   * hook_civicrm_custom() (afterCustomValues()). For every address-book
   * profile linked to the contact's Addresses under Billing or
   * Archive_Billing, dispatches CommerceCivicrmEvents::ORGANIZATION_TO_PROFILE
   * with the contact's name and custom values, so site code sets the
   * profile's company fields; a profile marked changed is saved. An order's
   * profiles are never linked and keep theirs. Runs under the loop guard.
   */
  public function pushOrganizationToProfiles(int $contact_id): void {
    if ($this->writing || !$this->isEnabled() || !$this->addressLinkReady()) {
      return;
    }
    try {
      $contact = \Civi\Api4\Contact::get(FALSE)
        ->addSelect('contact_type', 'organization_name', 'custom.*')
        ->addWhere('id', '=', $contact_id)
        ->execute()
        ->first();
      if (!$contact || ($contact['contact_type'] ?? '') !== 'Organization') {
        return;
      }
      $addresses = \Civi\Api4\Address::get(FALSE)
        ->addSelect('id', self::ADDRESS_LINK)
        ->addWhere('contact_id', '=', $contact_id)
        ->addWhere('location_type_id:name', 'IN', ['Billing', self::ROLE_ARCHIVES['Billing']])
        ->execute();
      $profile_ids = [];
      foreach ($addresses as $address) {
        array_push($profile_ids, ...self::linkedIds($address[self::ADDRESS_LINK] ?? NULL));
      }
      $profile_ids = array_values(array_unique($profile_ids));
      if (!$profile_ids) {
        return;
      }
      unset($contact['id'], $contact['contact_type']);

      $this->asWriter(function () use ($contact_id, $contact, $profile_ids): void {
        foreach ($this->entityTypeManager->getStorage('profile')->loadMultiple($profile_ids) as $profile) {
          $event = new OrganizationProfileEvent($profile, $contact_id, $contact);
          $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::ORGANIZATION_TO_PROFILE);
          if ($event->isProfileChanged()) {
            $profile->save();
          }
        }
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Writing CiviCRM Organization contact @contact to its address-book profiles failed: @error', [
        '@contact' => $contact_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Handles hook_civicrm_custom(): custom values written in CiviCRM.
   *
   * Values of a custom group extending contacts reach, on an Organization
   * contact, the address-book profiles linked to its billing Addresses
   * (pushOrganizationToProfiles()); values of any other entity change
   * nothing.
   */
  public function afterCustomValues(int $group_id, int $entity_id): void {
    if ($this->writing || !$this->civicrmHelper->initialize()) {
      return;
    }
    if (!isset($this->customGroupExtends[$group_id])) {
      try {
        $this->customGroupExtends[$group_id] = (string) (\Civi\Api4\CustomGroup::get(FALSE)
          ->addSelect('extends')
          ->addWhere('id', '=', $group_id)
          ->execute()
          ->first()['extends'] ?? '');
      }
      catch (\CRM_Core_Exception $e) {
        $this->logger->error('Looking up CiviCRM custom group @group failed: @error', [
          '@group' => $group_id,
          '@error' => $e->getMessage(),
        ]);
        return;
      }
    }
    if (in_array($this->customGroupExtends[$group_id], ['Contact', 'Organization'], TRUE)) {
      $this->pushOrganizationToProfiles($entity_id);
    }
  }

  /**
   * Writes a CiviCRM contact's names to every profile recording it.
   *
   * Called by hook_civicrm_post() on an Individual edit. Dispatches
   * CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE per profile, so site code
   * can set the prefix. Runs under the loop guard.
   */
  public function pushContactToProfiles(int $contact_id): void {
    if ($this->writing || !$this->isEnabled()) {
      return;
    }
    try {
      $profile_ids = $this->profileIdsRecording($contact_id);
      if (!$profile_ids || !$this->civicrmHelper->initialize()) {
        return;
      }
      $contact = \Civi\Api4\Contact::get(FALSE)
        ->addSelect('first_name', 'last_name', 'prefix_id:label')
        ->addWhere('id', '=', $contact_id)
        ->execute()
        ->first();
      if (!$contact) {
        return;
      }

      $this->writing = TRUE;
      foreach ($this->entityTypeManager->getStorage('profile')->loadMultiple($profile_ids) as $profile) {
        $changed = FALSE;
        if ($profile->hasField('address') && !$profile->get('address')->isEmpty()) {
          $address = $profile->get('address')->first()->getValue();
          $new_address = self::namesOntoAddress($address, $contact);
          if ($new_address !== $address) {
            $profile->get('address')->first()->setValue($new_address);
            $changed = TRUE;
          }
        }
        $event = new ContactNamesEvent($profile, $contact_id, $contact);
        $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE);
        if ($changed || $event->isProfileChanged()) {
          $profile->save();
        }
      }
    }
    catch (\Exception $e) {
      $this->logger->error('Writing CiviCRM contact @contact to its customer profiles failed: @error', [
        '@contact' => $contact_id,
        '@error' => $e->getMessage(),
      ]);
    }
    finally {
      $this->writing = FALSE;
    }
  }

  /**
   * Handles hook_civicrm_merge() of type 'sqls'.
   *
   * Two contacts that both have a WS user account are not merged: the merge's
   * transaction is marked rollback-only — CiviCRM has already moved the
   * merged-away contact's locations and custom data by now — and an exception
   * aborts it, before any profile is repointed. Otherwise every profile
   * recording the merged-away contact records the survivor, and the
   * merged-away contact's UFMatch row moves to the survivor when the merge
   * does not move the Users table itself.
   *
   * @param array $sqls
   *   The merge's SQL statements, by reference.
   * @param int $main_id
   *   The surviving contact.
   * @param int $other_id
   *   The merged-away contact.
   * @param array $tables
   *   The tables the merge moves.
   *
   * @throws \CRM_Core_Exception
   *   When both contacts have a WS user account.
   */
  public function onMerge(array &$sqls, int $main_id, int $other_id, array $tables): void {
    $main_user_ids = $this->userIdsOf($main_id);
    $other_user_ids = $this->userIdsOf($other_id);
    if ($main_user_ids && $other_user_ids) {
      \CRM_Core_Transaction::rollbackIfFalse(FALSE);
      throw new \CRM_Core_Exception((string) $this->t('Both contacts have a webshop user account (@main, @other): one CiviCRM contact per webshop user account, so they are not merged.', [
        '@main' => implode(', ', $main_user_ids),
        '@other' => implode(', ', $other_user_ids),
      ]));
    }

    if ($this->isEnabled()) {
      $this->writing = TRUE;
      try {
        $storage = $this->entityTypeManager->getStorage('profile');
        foreach ($storage->loadMultiple($this->profileIdsRecording($other_id)) as $profile) {
          $profile->set(self::FIELD, $main_id);
          $profile->save();
        }
      }
      finally {
        $this->writing = FALSE;
      }
    }

    if ($other_user_ids && !in_array('civicrm_uf_match', $tables, TRUE)) {
      $sqls[] = "UPDATE civicrm_uf_match SET contact_id = {$main_id} WHERE contact_id = {$other_id}";
    }
  }

  /**
   * The WS links recording a CiviCRM contact, as the reason a trash is refused.
   *
   * @return string|null
   *   The message naming the WS user accounts and customer profiles recording
   *   the contact; NULL when nothing does.
   */
  public function trashRefusal(int $contact_id): ?string {
    $user_ids = $this->userIdsOf($contact_id);
    $profile_ids = $this->isEnabled() ? array_values($this->profileIdsRecording($contact_id)) : [];
    if (!$user_ids && !$profile_ids) {
      return NULL;
    }
    $links = [];
    if ($user_ids) {
      $links[] = (string) $this->t('webshop user account @ids', ['@ids' => implode(', ', $user_ids)]);
    }
    if ($profile_ids) {
      $links[] = (string) $this->t('webshop customer profile @ids', ['@ids' => implode(', ', $profile_ids)]);
    }
    return (string) $this->t('This contact cannot be trashed while the webshop records it: @links.', ['@links' => implode('; ', $links)]);
  }

  /**
   * Whether CiviCRM carries the Address link field (Commerce_Profile.profile_id).
   *
   * Nothing is written between the profiles and the Addresses before it
   * exists; the install and update hooks create it.
   */
  public function addressLinkReady(): bool {
    if ($this->addressLinkReady === NULL) {
      $this->addressLinkReady = FALSE;
      if ($this->civicrmHelper->initialize()) {
        try {
          $this->addressLinkReady = \Civi\Api4\CustomField::get(FALSE)
            ->selectRowCount()
            ->addWhere('custom_group_id:name', '=', 'Commerce_Profile')
            ->addWhere('name', '=', 'profile_id')
            ->addWhere('is_active', '=', TRUE)
            ->execute()
            ->count() > 0;
        }
        catch (\CRM_Core_Exception $e) {
          $this->logger->error('Looking up the CiviCRM Address link field failed: @error', ['@error' => $e->getMessage()]);
        }
      }
    }
    return $this->addressLinkReady;
  }

  /**
   * Brings a renewal's profile to the contact's current address of a role.
   *
   * The contact is the one the order-placement write resolves for the
   * profile (addressContactId()); its current address is its live Address
   * under the role type. An address-book profile of the user account the
   * Address links fills the profile, which then names it
   * (address_book_profile_id), as Commerce's checkout does when the customer
   * picks an address-book entry. With none, the profile takes the Address's
   * country, postal code, city and street line — subscribers of the
   * ProfileAddressEvent fill site fields from the street line — keeps its
   * other fields and records the Address (RECORDED_ADDRESS) for the
   * order-placement write. The profile is not saved.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $profile
   *   The renewal's billing or shipping profile.
   * @param string $type
   *   The role type: 'Billing' or 'Delivery'.
   * @param int $uid
   *   The user id of the renewal's customer.
   *
   * @return bool
   *   TRUE when the profile was brought to the current address; FALSE, the
   *   profile left as it is, when the contact or its live Address is missing
   *   or CiviCRM is not available.
   */
  public function bringToCurrentAddress(ProfileInterface $profile, string $type, int $uid): bool {
    if (!isset(self::ROLE_ARCHIVES[$type]) || !$this->isEnabled() || !$this->addressLinkReady() || !$this->civicrmHelper->initialize()) {
      return FALSE;
    }
    try {
      $contact_id = $this->addressContactId($profile, $type);
      if (!$contact_id) {
        return FALSE;
      }
      $address = $this->addressQuery()
        ->addWhere('contact_id', '=', $contact_id)
        ->addWhere('location_type_id:name', '=', $type)
        ->addOrderBy('id', 'DESC')
        ->execute()
        ->first();
      if (!$address) {
        return FALSE;
      }

      $linked_ids = self::linkedIds($address[self::ADDRESS_LINK] ?? NULL);
      $linked = $linked_ids ? $this->entityTypeManager->getStorage('profile')->loadMultiple($linked_ids) : [];
      $owners = [];
      foreach ($linked as $profile_id => $linked_profile) {
        if ($linked_profile instanceof ProfileInterface && $linked_profile->bundle() === $profile->bundle()) {
          $owners[(int) $profile_id] = (int) $linked_profile->getOwnerId();
        }
      }
      $entry_id = self::addressBookEntryChoice($linked_ids, $owners, $uid);
      if ($entry_id) {
        $profile->populateFromProfile($linked[$entry_id]);
        $profile->setData('address_book_profile_id', $entry_id);
        $profile->unsetData('copy_to_address_book');
        $profile->unsetData(self::RECORDED_ADDRESS);
        return TRUE;
      }

      if (!$this->putAddressOntoProfile($profile, $address, TRUE)) {
        return FALSE;
      }
      $profile->unsetData('address_book_profile_id');
      $profile->setData(self::RECORDED_ADDRESS, (int) $address['id']);
      return TRUE;
    }
    catch (\Exception $e) {
      $this->logger->error('Bringing a renewal profile to the current CiviCRM @type address failed: @error', [
        '@type' => $type,
        '@error' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Records on a renewal's profile the contact's Address with its content.
   *
   * The Address of the role type or its archive counterpart, on the contact
   * the order-placement write resolves for the profile, whose content is the
   * profile's (sameContentChoice()), so the order-placement write makes that
   * Address live instead of creating another. The profile is not saved.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $profile
   *   The renewal's shipping or billing profile.
   * @param string $type
   *   The role type: 'Billing' or 'Delivery'.
   *
   * @return bool
   *   TRUE when an Address was recorded.
   */
  public function recordAddressWithContent(ProfileInterface $profile, string $type): bool {
    if (!isset(self::ROLE_ARCHIVES[$type]) || !$this->isEnabled() || !$this->addressLinkReady() || !$this->civicrmHelper->initialize()) {
      return FALSE;
    }
    try {
      $contact_id = $this->addressContactId($profile, $type);
      $values = self::crmAddressFromProfileAddress($this->addressOf($profile));
      if (!$contact_id || self::isEmptyAddress($values)) {
        return FALSE;
      }
      $addresses = $this->addressQuery()
        ->addWhere('contact_id', '=', $contact_id)
        ->addWhere('location_type_id:name', 'IN', [$type, self::ROLE_ARCHIVES[$type]])
        ->execute()
        ->getArrayCopy();
      $address_id = self::sameContentChoice($addresses, $values, $type);
      if (!$address_id) {
        return FALSE;
      }
      $profile->setData(self::RECORDED_ADDRESS, $address_id);
      return TRUE;
    }
    catch (\Exception $e) {
      $this->logger->error('Finding the CiviCRM @type Address of a renewal profile failed: @error', [
        '@type' => $type,
        '@error' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Writes a placed order's profiles to the CiviCRM Addresses.
   *
   * Runs on commerce_order.place.post_transition, after Commerce copied the
   * order's profiles into the address book, so each carries the id of its
   * address-book profile (address_book_profile_id). The billing profile is
   * written as the live billing address (Billing), each shipping profile as
   * the live delivery address (Delivery), on the contact the profile records;
   * a billing profile naming a company, on the company's Organization
   * contact (addressContactId()). The Address a renewal's profile records
   * (RECORDED_ADDRESS) is removed from every profile written, so no later
   * copy of it carries it.
   */
  public function writeOrderAddresses(OrderInterface $order): void {
    if (!$this->isEnabled() || !$this->addressLinkReady()) {
      return;
    }
    $handled = [];
    try {
      $billing_profile = $order->getBillingProfile();
      if ($billing_profile instanceof ProfileInterface) {
        $handled[] = $billing_profile;
        $this->writeProfileAddress($billing_profile, 'Billing');
      }
      if ($order->hasField('shipments')) {
        $written = [];
        foreach ($order->get('shipments')->referencedEntities() as $shipment) {
          $shipping_profile = $shipment->getShippingProfile();
          if ($shipping_profile instanceof ProfileInterface && !isset($written[$shipping_profile->id()])) {
            $written[$shipping_profile->id()] = TRUE;
            $handled[] = $shipping_profile;
            $this->writeProfileAddress($shipping_profile, 'Delivery');
          }
        }
      }
    }
    catch (\Exception $e) {
      $this->logger->error('Writing the addresses of order @order to CiviCRM failed: @error', [
        '@order' => $order->id(),
        '@error' => $e->getMessage(),
      ]);
    }
    foreach ($handled as $profile) {
      $this->dropRecordedAddress($profile);
    }
  }

  /**
   * Removes the CiviCRM Address a renewal's profile recorded, and saves it.
   */
  protected function dropRecordedAddress(ProfileInterface $profile): void {
    if ($profile->getData(self::RECORDED_ADDRESS) === NULL) {
      return;
    }
    try {
      $profile->unsetData(self::RECORDED_ADDRESS);
      $profile->save();
    }
    catch (\Exception $e) {
      $this->logger->error('Removing the recorded CiviCRM Address from profile @profile failed: @error', [
        '@profile' => $profile->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Writes an address-book profile edited on the user page to its Addresses.
   *
   * Every CiviCRM Address under Billing, Delivery or their archive
   * counterparts whose profile_id holds the profile's id takes the profile's
   * address, keeping its location type and flags. An Address under any other
   * type is left alone; a profile no such Address holds writes nothing.
   */
  public function writeAddressBookEdit(ProfileInterface $profile): void {
    if ($this->writing || !$profile->id() || !$this->addressLinkReady()) {
      return;
    }
    try {
      $values = self::crmAddressFromProfileAddress($this->addressOf($profile));
      if (self::isEmptyAddress($values)) {
        return;
      }
      $addresses = $this->addressQuery()
        ->addWhere(self::ADDRESS_LINK, 'CONTAINS', (int) $profile->id())
        ->addWhere('location_type_id:name', 'IN', self::WS_TYPES)
        ->execute();
      $this->asWriter(function () use ($addresses, $values): void {
        foreach ($addresses as $address) {
          if (!self::sameAddress($address, $values)) {
            \Civi\Api4\Address::update(FALSE)
              ->addWhere('id', '=', $address['id'])
              ->setValues(self::crmWriteValues($values))
              ->execute();
          }
        }
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Writing address-book profile @profile to CiviCRM failed: @error', [
        '@profile' => $profile->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Handles the delete of an address-book profile.
   *
   * Every CiviCRM Address holding the profile's id loses it. An Address under
   * Billing or Delivery that then holds no id and is not the contact's primary
   * Address is archived — moved to the archive counterpart of its type, its
   * billing flag cleared. An Address already archived, or under any other
   * type, stays where it is. An order's profile, owned by no user account, is
   * never linked and is skipped.
   */
  public function onProfileDelete(ProfileInterface $profile): void {
    if ($this->writing || !$profile->id() || !$profile->getOwnerId() || !$this->addressLinkReady()) {
      return;
    }
    $profile_id = (int) $profile->id();
    try {
      $addresses = $this->addressQuery()
        ->addWhere(self::ADDRESS_LINK, 'CONTAINS', $profile_id)
        ->execute();
      $this->asWriter(function () use ($addresses, $profile_id): void {
        foreach ($addresses as $address) {
          $ids = array_values(array_diff(self::linkedIds($address[self::ADDRESS_LINK] ?? NULL), [$profile_id]));
          $values = [self::ADDRESS_LINK => $ids ?: NULL];
          $type = $address['location_type_id:name'] ?? '';
          if (isset(self::ROLE_ARCHIVES[$type]) && !$ids && empty($address['is_primary'])) {
            $values['location_type_id:name'] = self::ROLE_ARCHIVES[$type];
            $values['is_billing'] = FALSE;
          }
          \Civi\Api4\Address::update(FALSE)
            ->addWhere('id', '=', $address['id'])
            ->setValues($values)
            ->execute();
        }
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Archiving the CiviCRM Addresses of deleted profile @profile failed: @error', [
        '@profile' => $profile_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Keeps an Address as it is before CiviCRM edits or deletes it.
   *
   * Called by hook_civicrm_pre(): after an edit the Address shows only its new
   * location type, after a delete its profile_id is gone with it.
   */
  public function beforeAddressChange(string $op, int $address_id): void {
    if ($this->writing || !in_array($op, ['edit', 'delete'], TRUE) || !$this->addressLinkReady()) {
      return;
    }
    try {
      $address = $this->addressQuery()->addWhere('id', '=', $address_id)->execute()->first();
      if ($address) {
        $this->addressesBefore[$address_id] = $address;
      }
    }
    catch (\CRM_Core_Exception $e) {
      $this->logger->error('Reading CiviCRM Address @address before its change failed: @error', [
        '@address' => $address_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Writes a CiviCRM Address change by staff to the address-book profiles.
   *
   * Called by hook_civicrm_post().
   * - Created under Billing or Delivery, or moved out of an archive type into
   *   one: the linked profiles are updated; an Address holding none updates
   *   the account's address-book profile with the same content, or creates
   *   one, with the contact's names and prefix, and links it. It is the live
   *   one: the contact's other Addresses under that type are archived.
   * - Moved from Billing or Delivery into an archive type, or deleted: the
   *   linked profiles are deleted, except one another Address under Billing
   *   or Delivery still links to, of whichever contact; the Address loses its
   *   ids.
   * - Edited under Billing, Delivery or their archive counterparts: the
   *   linked profiles take its address.
   * - Under any other type: nothing.
   */
  public function afterAddressChange(string $op, int $address_id): void {
    $before = $this->addressesBefore[$address_id] ?? NULL;
    unset($this->addressesBefore[$address_id]);
    if ($this->writing || !$this->addressLinkReady()) {
      return;
    }
    try {
      if ($op === 'delete') {
        if ($before && in_array($before['location_type_id:name'] ?? '', self::WS_TYPES, TRUE)) {
          $this->asWriter(fn () => $this->deleteLinkedProfiles($before, FALSE));
        }
        return;
      }
      if (!in_array($op, ['create', 'edit'], TRUE)) {
        return;
      }
      $address = $this->addressQuery()->addWhere('id', '=', $address_id)->execute()->first();
      if (!$address) {
        return;
      }
      $type = $address['location_type_id:name'] ?? '';
      $old_type = $op === 'edit' ? ($before['location_type_id:name'] ?? $type) : NULL;
      $this->asWriter(function () use ($op, $address, $type, $old_type): void {
        if (isset(self::ROLE_ARCHIVES[$type]) && ($op === 'create' || in_array($old_type, self::ARCHIVE_TYPES, TRUE))) {
          $this->addressArrived($address, $type);
        }
        elseif ($op === 'edit' && in_array($type, self::ARCHIVE_TYPES, TRUE) && isset(self::ROLE_ARCHIVES[$old_type])) {
          $this->deleteLinkedProfiles($address, TRUE);
        }
        elseif ($op === 'edit' && in_array($type, self::WS_TYPES, TRUE)) {
          $this->updateLinkedProfiles($address);
        }
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Writing CiviCRM Address @address to its customer profiles failed: @error', [
        '@address' => $address_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Adds profile ids to the profile_id field of CiviCRM Addresses.
   *
   * An Address that no longer exists is skipped. Runs under the loop guard.
   *
   * @param array $links
   *   Lists of profile ids, keyed by CiviCRM Address id.
   *
   * @throws \CRM_Core_Exception
   *   When CiviCRM refuses a write.
   */
  public function addAddressLinks(array $links): void {
    $this->addressLinkReady = NULL;
    $this->asWriter(function () use ($links): void {
      foreach (array_chunk(array_keys($links), 100) as $address_ids) {
        $addresses = \Civi\Api4\Address::get(FALSE)
          ->addSelect('id', self::ADDRESS_LINK)
          ->addWhere('id', 'IN', $address_ids)
          ->execute()
          ->indexBy('id');
        foreach ($address_ids as $address_id) {
          if (!isset($addresses[$address_id])) {
            continue;
          }
          $ids = self::linkedIds(array_merge(
            self::linkedIds($addresses[$address_id][self::ADDRESS_LINK] ?? NULL),
            self::linkedIds($links[$address_id])
          ));
          \Civi\Api4\Address::update(FALSE)
            ->addWhere('id', '=', $address_id)
            ->addValue(self::ADDRESS_LINK, $ids)
            ->execute();
        }
      }
    });
  }

  /**
   * The ids of the customer profiles recording a CiviCRM contact.
   */
  public function profileIdsRecording(int $contact_id): array {
    return $this->entityTypeManager->getStorage('profile')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'customer')
      ->condition(self::FIELD, $contact_id)
      ->execute();
  }

  /**
   * Puts a WS user account's e-mail under Billing on its CiviCRM contact.
   *
   * Called at account creation and at login, after the WS module civicrm has
   * linked the account (civicrm_uf_match), and when the account's e-mail
   * changes: the writes of billingEmailPlan(), then uf_name. An account
   * already there writes nothing. Runs under the loop guard.
   */
  public function writeAccountEmail(UserInterface $account): void {
    $email = self::normalisedEmail($account->getEmail());
    if ($this->writing || $email === '' || !$account->id() || !$this->civicrmHelper->initialize()) {
      return;
    }
    try {
      $contact_id = $this->contactIdOfUser((int) $account->id());
      if (!$contact_id) {
        return;
      }
      $plan = self::billingEmailPlan($this->emailRecords($contact_id), $email);
      $this->asWriter(function () use ($contact_id, $plan, $account, $email): void {
        $this->applyBillingEmailPlan($contact_id, $plan);
        $this->writeUfName((int) $account->id(), $email);
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Writing the e-mail of user account @uid to CiviCRM failed: @error', [
        '@uid' => $account->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Handles a WS user account save: its e-mail changed, letter case aside.
   */
  public function onAccountUpdate(UserInterface $account): void {
    $original = $account->getOriginal();
    if ($this->writing || !$original instanceof UserInterface || self::sameEmail($original->getEmail(), $account->getEmail())) {
      return;
    }
    $this->writeAccountEmail($account);
  }

  /**
   * Sorts the CiviCRM contacts holding an e-mail, as emailHolders() does.
   *
   * @return array
   *   The lists of emailHolders(), empty when CiviCRM is not available.
   */
  public function knownEmailHolders(string $email): array {
    $holders = ['live' => [], 'primary_billing' => [], 'live_with_account' => [], 'archived' => []];
    $email = self::normalisedEmail($email);
    if ($email === '' || !$this->civicrmHelper->initialize()) {
      return $holders;
    }
    try {
      $records = \Civi\Api4\Email::get(FALSE)
        ->addSelect('contact_id', 'location_type_id:name', 'is_primary', 'contact_id.contact_type', 'contact_id.is_deleted')
        ->addWhere('email', '=', $email)
        ->execute()
        ->getArrayCopy();
      $contact_ids = array_values(array_unique(array_map(fn (array $record): int => (int) $record['contact_id'], $records)));
      $linked = [];
      if ($contact_ids) {
        $linked = array_map('intval', \Civi\Api4\UFMatch::get(FALSE)
          ->addSelect('contact_id')
          ->addWhere('contact_id', 'IN', $contact_ids)
          ->execute()
          ->column('contact_id'));
      }
      foreach ($records as &$record) {
        $record['has_account'] = in_array((int) $record['contact_id'], $linked, TRUE);
      }
      unset($record);
      return self::emailHolders($records);
    }
    catch (\CRM_Core_Exception $e) {
      $this->logger->error('Looking up the CiviCRM contacts holding @email failed: @error', [
        '@email' => $email,
        '@error' => $e->getMessage(),
      ]);
      return $holders;
    }
  }

  /**
   * Links a WS user account to its CiviCRM contact.
   *
   * Called at account creation and at login, before the user hooks of the WS
   * module civicrm, for an account without a civicrm_uf_match row: the row is
   * written to the contact accountContactChoice() names, or to a new
   * Individual with the account's e-mail as its record under Billing. No
   * Delivery or Archive_Delivery record finds or links anyone. The WS module
   * civicrm's hooks then find the row and leave it. Runs under the loop guard.
   */
  public function linkAccount(UserInterface $account): void {
    $email = self::normalisedEmail($account->getEmail());
    if ($this->writing || $email === '' || !$account->id() || !$this->civicrmHelper->initialize()) {
      return;
    }
    try {
      if ($this->contactIdOfUser((int) $account->id())) {
        return;
      }
      $contact_id = self::accountContactChoice($this->knownEmailHolders($email));
      $this->asWriter(function () use ($account, $email, $contact_id): void {
        if (!$contact_id) {
          $contact_id = (int) \Civi\Api4\Contact::create(FALSE)
            ->setValues([
              'contact_type' => 'Individual',
              'display_name' => $email,
              'sort_name' => $email,
            ])
            ->execute()
            ->first()['id'];
          \Civi\Api4\Email::create(FALSE)
            ->setValues([
              'contact_id' => $contact_id,
              'email' => $email,
              'location_type_id:name' => 'Billing',
              'is_primary' => TRUE,
            ])
            ->execute();
        }
        \Civi\Api4\UFMatch::create(FALSE)
          ->setValues([
            'uf_id' => (int) $account->id(),
            'uf_name' => $email,
            'contact_id' => $contact_id,
            'domain_id' => \CRM_Core_Config::domainID(),
          ])
          ->execute();
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Linking user account @uid to its CiviCRM contact failed: @error', [
        '@uid' => $account->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Makes a new WS user account's customer profiles from its CiviCRM contact.
   *
   * Called at account creation, once the account is linked: for the
   * contact's live Billing Address and live Delivery Address that carry no
   * profile link, the address-book profile the way an Address arriving under
   * a role type makes one (addressArrived()) — one profile for both when
   * their content is the same, the Billing one first so it becomes the
   * default. Of several live Addresses under one role type, the primary one is
   * used, else the newest, and the others are archived. Runs under the loop
   * guard.
   */
  public function createAccountProfiles(UserInterface $account): void {
    if ($this->writing || !$account->id() || !$this->addressLinkReady()) {
      return;
    }
    try {
      $contact_id = $this->contactIdOfUser((int) $account->id());
      if (!$contact_id) {
        return;
      }
      $addresses = $this->addressQuery()
        ->addWhere('contact_id', '=', $contact_id)
        ->addWhere('location_type_id:name', 'IN', array_keys(self::ROLE_ARCHIVES))
        ->execute()
        ->getArrayCopy();
      $this->asWriter(function () use ($addresses): void {
        foreach (array_keys(self::ROLE_ARCHIVES) as $type) {
          $address = self::accountAddressChoice(array_filter($addresses, fn (array $address): bool => ($address['location_type_id:name'] ?? '') === $type));
          if ($address && !self::linkedIds($address[self::ADDRESS_LINK] ?? NULL)) {
            $this->addressArrived($address, $type);
          }
        }
      });
    }
    catch (\Exception $e) {
      $this->logger->error('Making the customer profiles of user account @uid failed: @error', [
        '@uid' => $account->id(),
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Whether an e-mail is a live record of a contact other than the account's.
   *
   * The refusal on the WS of an account's new e-mail. Records under an
   * archive location type, and trashed contacts, do not count.
   */
  public function emailLiveOnOtherContact(string $email, int $uid): bool {
    if (!$this->civicrmHelper->initialize()) {
      return FALSE;
    }
    return $this->liveEmailCount($email, $this->contactIdOfUser($uid)) > 0;
  }

  /**
   * Checks the e-mails of a CiviCRM form that saves a contact's e-mails.
   *
   * Called by hook_civicrm_validateForm() for the contact form and the inline
   * e-mail form, which submit every e-mail of the contact. For a contact with
   * a WS user account: an e-mail under Billing that no Billing record holds
   * yet is refused when another WS user account or another contact's live
   * record holds it; a form that leaves no e-mail under Billing while the
   * contact has one is refused. hook_civicrm_pre() leaves the save of a
   * checked contact to the form.
   *
   * @param int $contact_id
   *   The form's contact.
   * @param array $emails
   *   The submitted e-mail blocks, by block number.
   *
   * @return array
   *   Error messages keyed by form element name.
   */
  public function validateEmailForm(int $contact_id, array $emails): array {
    if (!$this->civicrmHelper->initialize()) {
      return [];
    }
    $uids = $this->userIdsOf($contact_id);
    if (!$uids) {
      return [];
    }
    $this->emailFormChecked[$contact_id] = TRUE;

    $billing_type_id = (int) array_search('Billing', $this->locationTypeNames(), TRUE);
    $live = [];
    foreach ($this->emailRecords($contact_id) as $record) {
      if (($record['location_type_id:name'] ?? '') === 'Billing') {
        $live[] = self::normalisedEmail($record['email']);
      }
    }
    $submitted = [];
    foreach ($emails as $block => $values) {
      $email = self::normalisedEmail($values['email'] ?? '');
      if ($email !== '' && (int) ($values['location_type_id'] ?? 0) === $billing_type_id) {
        $submitted[$block] = $email;
      }
    }

    $errors = [];
    if ($live && !$submitted) {
      $errors['email[' . (array_key_first($emails) ?? 1) . '][location_type_id]'] = $this->onlyBillingEmailRefusal();
    }
    foreach ($submitted as $block => $email) {
      $refusal = in_array($email, $live, TRUE) ? NULL : $this->billingEmailRefusal($email, $contact_id, $uids);
      if ($refusal !== NULL) {
        $errors["email[$block][email]"] = $refusal;
      }
    }
    return $errors;
  }

  /**
   * Keeps an e-mail record before CiviCRM writes it, and refuses the write.
   *
   * Called by hook_civicrm_pre(). For a contact with a WS user account, the
   * writes no CiviCRM form checked: a record edited, created or moved under
   * Billing whose e-mail another WS user account or another contact's live
   * record holds, and the contact's only record under Billing moved to
   * another location type or deleted.
   *
   * @throws \CRM_Core_Exception
   *   When the write is refused.
   */
  public function beforeEmailChange(string $op, ?int $email_id, array $params): void {
    if ($this->writing || !in_array($op, ['create', 'edit', 'delete'], TRUE) || !$this->civicrmHelper->initialize()) {
      return;
    }
    $before = $email_id ? $this->emailRecord($email_id) : NULL;
    $contact_id = (int) ($params['contact_id'] ?? $before['contact_id'] ?? 0);
    $uids = $contact_id ? $this->userIdsOf($contact_id) : [];
    if (!$uids) {
      return;
    }
    if ($before) {
      $this->emailsBefore[$email_id] = $before;
    }
    if (!empty($this->emailFormChecked[$contact_id])) {
      return;
    }

    $own_before = $before && (int) $before['contact_id'] === $contact_id;
    $type_before = $own_before ? ($before['location_type_id:name'] ?? NULL) : NULL;
    $type_after = $type_before;
    if ($op === 'delete') {
      $type_after = NULL;
    }
    elseif (!empty($params['location_type_id'])) {
      $type_after = $this->locationTypeNames()[(int) $params['location_type_id']] ?? NULL;
    }
    $email_after = (string) ($params['email'] ?? $before['email'] ?? '');

    if ($type_after === 'Billing' && ($type_before !== 'Billing' || !self::sameEmail($before['email'] ?? '', $email_after))) {
      $refusal = $this->billingEmailRefusal($email_after, $contact_id, $uids, $email_id);
      if ($refusal !== NULL) {
        throw new \CRM_Core_Exception($refusal);
      }
    }
    if ($type_before === 'Billing' && $type_after !== 'Billing' && !$this->otherBillingEmailCount($contact_id, (int) $email_id)) {
      throw new \CRM_Core_Exception($this->onlyBillingEmailRefusal());
    }
  }

  /**
   * Notes a CiviCRM e-mail record written under Billing, for afterEmailCommit().
   *
   * Called by hook_civicrm_post(). For a contact with a WS user account: a
   * record created or moved under Billing, or a Billing record whose e-mail
   * changed. Nothing is written yet — a CiviCRM form saves every e-mail block
   * in turn and would write an archived record back. Records under any other
   * location type change nothing.
   */
  public function afterEmailChange(string $op, int $email_id): void {
    $before = $this->emailsBefore[$email_id] ?? NULL;
    unset($this->emailsBefore[$email_id]);
    if ($this->writing || !in_array($op, ['create', 'edit'], TRUE) || !$this->civicrmHelper->initialize()) {
      return;
    }
    try {
      $email = $this->emailRecord($email_id);
      if (!$email || ($email['location_type_id:name'] ?? '') !== 'Billing') {
        return;
      }
      $contact_id = (int) $email['contact_id'];
      if (($op === 'edit' && !$before) || !$this->userIdsOf($contact_id)) {
        return;
      }
      $moved_in = $op === 'create'
        || (int) $before['contact_id'] !== $contact_id
        || ($before['location_type_id:name'] ?? '') !== 'Billing';
      if (!$moved_in && self::sameEmail($before['email'] ?? '', $email['email'] ?? '')) {
        return;
      }
      $pending = $this->emailChangesPending[$email_id] ?? NULL;
      $this->emailChangesPending[$email_id] = [
        'contact_id' => $contact_id,
        'moved_in' => $moved_in || !empty($pending['moved_in']),
        'before' => $pending['before'] ?? ($before['email'] ?? NULL),
      ];
    }
    catch (\Exception $e) {
      $this->logger->error('Reading CiviCRM e-mail @email after its change failed: @error', [
        '@email' => $email_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Handles the Billing e-mails written in CiviCRM, once the save committed.
   *
   * Called by hook_civicrm_postCommit(). Per contact, each noted record still
   * under Billing: created or moved there, it is the live one — the contact's
   * other Billing records archived, the flags as billingEmailPlan() passes
   * them; its e-mail changed, the earlier e-mail is kept in a new record under
   * Archive_Billing. Then the contact's live Billing e-mail is written to
   * uf_name and to the WS user account, letter case aside. A CiviCRM save
   * rolled back left no change to find. Runs under the loop guard.
   */
  public function afterEmailCommit(): void {
    if ($this->writing || !$this->emailChangesPending || !$this->civicrmHelper->initialize()) {
      return;
    }
    $by_contact = [];
    foreach ($this->emailChangesPending as $email_id => $change) {
      $by_contact[$change['contact_id']][$email_id] = $change;
    }
    $this->emailChangesPending = [];
    ksort($by_contact);
    foreach ($by_contact as $contact_id => $changes) {
      try {
        ksort($changes);
        $this->asWriter(function () use ($contact_id, $changes): void {
          foreach ($changes as $email_id => $change) {
            $records = array_column($this->emailRecords($contact_id), NULL, 'id');
            $record = $records[$email_id] ?? NULL;
            if (!$record || ($record['location_type_id:name'] ?? '') !== 'Billing') {
              continue;
            }
            if ($change['moved_in']) {
              $this->applyBillingEmailPlan($contact_id, self::billingEmailPlan($records, $record['email'], $email_id));
            }
            elseif ($change['before'] !== NULL && !self::sameEmail($change['before'], $record['email'])) {
              \Civi\Api4\Email::create(FALSE)
                ->setValues([
                  'contact_id' => $contact_id,
                  'email' => $change['before'],
                  'location_type_id:name' => self::ROLE_ARCHIVES['Billing'],
                  'is_primary' => FALSE,
                  'is_bulkmail' => FALSE,
                ])
                ->execute();
            }
          }
          $this->writeBillingEmailToAccounts($contact_id);
        });
      }
      catch (\Exception $e) {
        $this->logger->error('Writing the Billing e-mail of CiviCRM contact @contact to its user account failed: @error', [
          '@contact' => $contact_id,
          '@error' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Writes a contact's live Billing e-mail to uf_name and its WS user account.
   */
  protected function writeBillingEmailToAccounts(int $contact_id): void {
    $billing = array_filter($this->emailRecords($contact_id), fn (array $record): bool => ($record['location_type_id:name'] ?? '') === 'Billing');
    if (!$billing) {
      return;
    }
    $email = end($billing)['email'];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($this->userIdsOf($contact_id)) as $user) {
      if (!$user instanceof UserInterface) {
        continue;
      }
      $this->writeUfName((int) $user->id(), $email);
      if (!self::sameEmail($user->getEmail(), $email)) {
        $user->setEmail($email);
        $user->save();
      }
    }
  }

  /**
   * The CiviCRM contact of the order's customer, from UFMatch.
   */
  protected function buyerContactId(OrderInterface $order): ?int {
    $customer = $order->getCustomer();
    if (!$customer || $customer->isAnonymous()) {
      return NULL;
    }
    $contact_id = $this->contactUpdater->getContactIdByUser($customer);
    return $contact_id ? (int) $contact_id : NULL;
  }

  /**
   * The contact a delivery profile records: the buyer's in the same name.
   */
  protected function deliveryContactId(ProfileInterface $delivery_profile, ?ProfileInterface $billing_profile, ?int $buyer_contact_id): ?int {
    if (!$buyer_contact_id || !$billing_profile) {
      return NULL;
    }
    return self::sameName($this->addressOf($delivery_profile), $this->addressOf($billing_profile)) ? $buyer_contact_id : NULL;
  }

  /**
   * The recipient's contact for a delivery profile in another name.
   *
   * Found by name among the buyer's recipients, else created. Either way it
   * joins them first, so a later shipping profile of the same order in the
   * same name finds it: Commerce copies an order's profiles into the address
   * book only after placement.
   *
   * @param \Drupal\profile\Entity\ProfileInterface $delivery_profile
   *   The delivery profile.
   * @param int $buyer_uid
   *   The user id of the order's customer.
   * @param array $recipients
   *   The buyer's recipients, as matchRecipient() takes them; by reference.
   *
   * @return int|null
   *   The contact id; NULL when the profile carries no name or CiviCRM
   *   refused the create.
   */
  protected function recipientContactId(ProfileInterface $delivery_profile, int $buyer_uid, array &$recipients): ?int {
    $address = $this->addressOf($delivery_profile);
    $contact_id = self::matchRecipient($address, $buyer_uid, $recipients) ?? $this->createRecipientContact($delivery_profile);
    if ($contact_id) {
      array_unshift($recipients, ['buyer' => $buyer_uid, 'contact_id' => $contact_id, 'address' => $address]);
    }
    return $contact_id;
  }

  /**
   * The buyer's recipients recorded before this order.
   *
   * The contacts the buyer's address-book profiles record, then those the
   * shipping profiles of the buyer's earlier placed orders record, newest
   * order first: an order's profiles belong to no user account, so a
   * recipient the customer did not keep in the address book is found only
   * there. The buyer's own contact is no recipient.
   *
   * @return array
   *   The recipients, as matchRecipient() takes them.
   */
  protected function buyerRecipients(OrderInterface $order, int $buyer_contact_id): array {
    $uid = (int) $order->getCustomerId();
    $profile_storage = $this->entityTypeManager->getStorage('profile');
    $profile_ids = array_values($profile_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'customer')
      ->condition('uid', $uid)
      ->exists(self::FIELD)
      ->execute());

    if ($this->entityTypeManager->hasDefinition('commerce_shipment')) {
      $order_ids = $this->entityTypeManager->getStorage('commerce_order')->getQuery()
        ->accessCheck(FALSE)
        ->condition('uid', $uid)
        ->condition('state', 'draft', '<>')
        ->condition('order_id', $order->id(), '<>')
        ->execute();
      if ($order_ids) {
        $shipment_storage = $this->entityTypeManager->getStorage('commerce_shipment');
        $shipment_ids = $shipment_storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('order_id', $order_ids, 'IN')
          ->sort('order_id', 'DESC')
          ->execute();
        foreach ($shipment_storage->loadMultiple($shipment_ids) as $shipment) {
          $profile_id = (int) $shipment->get('shipping_profile')->target_id;
          if ($profile_id) {
            $profile_ids[] = $profile_id;
          }
        }
      }
    }

    $recipients = [];
    foreach ($profile_storage->loadMultiple(array_unique($profile_ids)) as $profile) {
      $contact_id = $profile->hasField(self::FIELD) ? $this->recordedContactId($profile) : NULL;
      if ($contact_id && $contact_id !== $buyer_contact_id) {
        $recipients[] = ['buyer' => $uid, 'contact_id' => $contact_id, 'address' => $this->addressOf($profile)];
      }
    }
    return $recipients;
  }

  /**
   * Creates the CiviCRM Individual of a recipient's delivery profile.
   *
   * With the profile's first and last name; the prefix follows through
   * writeNamesToCrm(), whose event lets site code add it. The contact is
   * left to CiviCRM's dedupe tools, never matched across CiviCRM.
   *
   * @return int|null
   *   The new contact's id; NULL when the profile carries no name or CiviCRM
   *   refused the create.
   */
  protected function createRecipientContact(ProfileInterface $profile): ?int {
    $names = array_filter(self::contactNamesFromAddress($this->addressOf($profile)), 'strlen');
    if (!$names || !$this->civicrmHelper->initialize()) {
      return NULL;
    }
    try {
      $contact_id = (int) \Civi\Api4\Contact::create(FALSE)
        ->setValues($names + ['contact_type' => 'Individual'])
        ->execute()
        ->first()['id'];
    }
    catch (\CRM_Core_Exception $e) {
      $this->logger->error('Creating the CiviCRM contact of the recipient on profile @profile failed: @error', [
        '@profile' => $profile->id(),
        '@error' => $e->getMessage(),
      ]);
      return NULL;
    }
    $this->writeNamesToCrm($profile, $contact_id);
    return $contact_id;
  }

  /**
   * Records the profile's contact on the address-book copy of it.
   *
   * The address-book profile named by address_book_profile_id is either a
   * copy of this profile or the entry it was pre-filled from; it takes this
   * profile's contact only while its fields still equal this profile's.
   */
  protected function recordOnAddressBookCopy(ProfileInterface $profile): void {
    $address_book_profile_id = $profile->getData('address_book_profile_id');
    if (!$address_book_profile_id) {
      return;
    }
    $address_book_profile = $this->entityTypeManager->getStorage('profile')->load($address_book_profile_id);
    if (!$address_book_profile instanceof ProfileInterface || !$address_book_profile->hasField(self::FIELD)) {
      return;
    }
    $field_names = [];
    foreach ($profile->getFieldDefinitions() as $field_name => $definition) {
      if (!$definition instanceof BaseFieldDefinition && $field_name !== self::FIELD) {
        $field_names[] = $field_name;
      }
    }
    if (!$address_book_profile->equalToProfile($profile, $field_names)) {
      return;
    }
    if ($this->setRecordedContact($address_book_profile, $this->recordedContactId($profile))) {
      $address_book_profile->save();
    }
  }

  /**
   * The CiviCRM contact a profile records.
   */
  protected function recordedContactId(ProfileInterface $profile): ?int {
    $item = $profile->get(self::FIELD);
    return $item->isEmpty() ? NULL : (int) $item->value;
  }

  /**
   * Sets the contact a profile records.
   *
   * @return bool
   *   TRUE when it changed.
   */
  protected function setRecordedContact(ProfileInterface $profile, ?int $contact_id): bool {
    if ($this->recordedContactId($profile) === $contact_id) {
      return FALSE;
    }
    $profile->set(self::FIELD, $contact_id);
    return TRUE;
  }

  /**
   * The WS user account ids linked to a CiviCRM contact.
   */
  protected function userIdsOf(int $contact_id): array {
    if (!$this->civicrmHelper->initialize()) {
      return [];
    }
    return \Civi\Api4\UFMatch::get(FALSE)
      ->addSelect('uf_id')
      ->addWhere('contact_id', '=', $contact_id)
      ->execute()
      ->column('uf_id');
  }

  /**
   * A profile's address item values.
   */
  protected function addressOf(ProfileInterface $profile): array {
    if (!$profile->hasField('address') || $profile->get('address')->isEmpty()) {
      return [];
    }
    return $profile->get('address')->first()->getValue();
  }

  /**
   * The CiviCRM contact an order profile's Address of a role belongs to.
   *
   * The contact the profile records; for the billing address of a billing
   * profile naming a company, the company's Organization contact
   * (resolveOrganization()), which the order's placement has created or
   * given the tax number by then — none when CiviCRM does not hold it. A
   * profile recording no contact has no Address.
   */
  protected function addressContactId(ProfileInterface $profile, string $type): ?int {
    $contact_id = $profile->hasField(self::FIELD) ? $this->recordedContactId($profile) : NULL;
    if (!$contact_id || $type !== 'Billing') {
      return $contact_id;
    }
    $event = $this->billingOrganization($profile);
    return $event->isCompany() ? $this->resolveOrganization($event) : $contact_id;
  }

  /**
   * Writes an order profile as the contact's live Address of a role.
   *
   * The Address is the contact's one of that role — under the role type or
   * its archive counterpart — whose profile_id holds the address-book
   * profile's id; else the one a renewal's profile records
   * (RECORDED_ADDRESS); else the contact's Address under the role type with
   * the same content; else a new one. It takes the profile's address under
   * the role type and holds the address-book profile's id —
   * none when the customer did not keep the address in the address book. A
   * billing address's address-book profile id then leaves the Addresses
   * under Billing and Archive_Billing of every other contact: an address-book
   * profile switched between a private and a company purchase, or to another
   * company, is linked to one contact's billing address.
   */
  protected function writeProfileAddress(ProfileInterface $profile, string $type): void {
    $contact_id = $this->addressContactId($profile, $type);
    if (!$contact_id) {
      return;
    }
    $values = self::crmAddressFromProfileAddress($this->addressOf($profile));
    if (self::isEmptyAddress($values)) {
      return;
    }
    $book_id = (int) $profile->getData('address_book_profile_id', 0);
    $addresses = $this->addressQuery()
      ->addWhere('contact_id', '=', $contact_id)
      ->addWhere('location_type_id:name', 'IN', [$type, self::ROLE_ARCHIVES[$type]])
      ->execute()
      ->getArrayCopy();

    $target = NULL;
    if ($book_id) {
      foreach ($addresses as $address) {
        if (in_array($book_id, self::linkedIds($address[self::ADDRESS_LINK] ?? NULL), TRUE)) {
          $target = $address;
          break;
        }
      }
    }
    $recorded_id = (int) $profile->getData(self::RECORDED_ADDRESS, 0);
    if (!$target && $recorded_id) {
      foreach ($addresses as $address) {
        if ((int) $address['id'] === $recorded_id) {
          $target = $address;
          break;
        }
      }
    }
    if (!$target) {
      foreach ($addresses as $address) {
        if (($address['location_type_id:name'] ?? '') === $type && self::sameAddress($address, $values)) {
          $target = $address;
          break;
        }
      }
    }

    $this->asWriter(function () use ($contact_id, $values, $book_id, $type, $target): void {
      $write = self::crmWriteValues($values) + ['location_type_id:name' => $type];
      if ($target) {
        $ids = self::linkedIds($target[self::ADDRESS_LINK] ?? NULL);
        if ($book_id && !in_array($book_id, $ids, TRUE)) {
          $ids[] = $book_id;
        }
        $write[self::ADDRESS_LINK] = $ids ?: NULL;
        \Civi\Api4\Address::update(FALSE)
          ->addWhere('id', '=', $target['id'])
          ->setValues($write)
          ->execute();
        $address_id = (int) $target['id'];
      }
      else {
        $write['contact_id'] = $contact_id;
        if ($book_id) {
          $write[self::ADDRESS_LINK] = [$book_id];
        }
        $address_id = (int) \Civi\Api4\Address::create(FALSE)
          ->setValues($write)
          ->execute()
          ->first()['id'];
      }
      $this->makeLive($contact_id, $address_id, $type);
      if ($type === 'Billing' && $book_id) {
        $this->unlinkOtherContactsBilling($book_id, $contact_id);
      }
    });
  }

  /**
   * Removes an address-book profile's id from other contacts' billing Addresses.
   *
   * Their Addresses under Billing and Archive_Billing holding it lose it and
   * keep their location type and flags.
   *
   * @param int $profile_id
   *   The address-book profile.
   * @param int $contact_id
   *   The contact whose billing address it is linked to.
   */
  protected function unlinkOtherContactsBilling(int $profile_id, int $contact_id): void {
    $addresses = \Civi\Api4\Address::get(FALSE)
      ->addSelect('id', self::ADDRESS_LINK)
      ->addWhere(self::ADDRESS_LINK, 'CONTAINS', $profile_id)
      ->addWhere('location_type_id:name', 'IN', ['Billing', self::ROLE_ARCHIVES['Billing']])
      ->addWhere('contact_id', '!=', $contact_id)
      ->execute();
    foreach ($addresses as $address) {
      $ids = array_values(array_diff(self::linkedIds($address[self::ADDRESS_LINK] ?? NULL), [$profile_id]));
      \Civi\Api4\Address::update(FALSE)
        ->addWhere('id', '=', $address['id'])
        ->addValue(self::ADDRESS_LINK, $ids ?: NULL)
        ->execute();
    }
  }

  /**
   * Makes an Address the contact's live one of its role.
   *
   * The contact's other Addresses under the role type are moved to its
   * archive counterpart, their billing flag cleared. When one of them is the
   * primary Address, this one takes the primary flag first: CiviCRM keeps a
   * primary Address primary until another takes the flag. A billing address
   * takes the billing flag; CiviCRM clears it on the contact's others.
   */
  protected function makeLive(int $contact_id, int $address_id, string $type): void {
    $others = \Civi\Api4\Address::get(FALSE)
      ->addSelect('id', 'is_primary')
      ->addWhere('contact_id', '=', $contact_id)
      ->addWhere('location_type_id:name', '=', $type)
      ->addWhere('id', '!=', $address_id)
      ->execute();
    foreach ($others as $other) {
      if (!empty($other['is_primary'])) {
        \Civi\Api4\Address::update(FALSE)
          ->addWhere('id', '=', $address_id)
          ->addValue('is_primary', TRUE)
          ->execute();
        break;
      }
    }
    foreach ($others as $other) {
      \Civi\Api4\Address::update(FALSE)
        ->addWhere('id', '=', $other['id'])
        ->addValue('location_type_id:name', self::ROLE_ARCHIVES[$type])
        ->addValue('is_billing', FALSE)
        ->execute();
    }
    if ($type === 'Billing') {
      \Civi\Api4\Address::update(FALSE)
        ->addWhere('id', '=', $address_id)
        ->addValue('is_billing', TRUE)
        ->execute();
    }
  }

  /**
   * An Address arrived under a role type by staff: created, or unarchived.
   *
   * On a contact with a WS user account, the profiles it links are updated;
   * holding none, the account's address-book profile with the same content
   * is updated, or one is created, recording the contact with its names and
   * prefix, and linked. The Address becomes the live one of its role.
   */
  protected function addressArrived(array $address, string $type): void {
    $contact_id = (int) $address['contact_id'];
    $user = $this->userOf($contact_id);
    if (!$user) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('profile');
    $profiles = $storage->loadMultiple(self::linkedIds($address[self::ADDRESS_LINK] ?? NULL));
    if ($profiles) {
      foreach ($profiles as $profile) {
        $this->saveAddressOntoProfile($profile, $address);
      }
    }
    else {
      /** @var \Drupal\profile\Entity\ProfileInterface $profile */
      $profile = $this->addressBookProfileWithAddress((int) $user->id(), $address)
        ?? $storage->create(['type' => 'customer', 'uid' => $user->id(), 'status' => TRUE]);
      $contact = \Civi\Api4\Contact::get(FALSE)
        ->addSelect('first_name', 'last_name', 'prefix_id:label')
        ->addWhere('id', '=', $contact_id)
        ->execute()
        ->first() ?? [];
      if ($profile->hasField('address')) {
        // The Address first: an address item without a country is empty and
        // would drop the names.
        $profile->set('address', self::namesOntoAddress(self::crmAddressOntoProfileAddress($this->addressOf($profile), $address), $contact));
      }
      if ($profile->hasField(self::FIELD)) {
        $profile->set(self::FIELD, $contact_id);
      }
      $this->eventDispatcher->dispatch(new ContactNamesEvent($profile, $contact_id, $contact), CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE);
      if (!$this->saveAddressOntoProfile($profile, $address, TRUE)) {
        return;
      }
      \Civi\Api4\Address::update(FALSE)
        ->addWhere('id', '=', $address['id'])
        ->addValue(self::ADDRESS_LINK, [(int) $profile->id()])
        ->execute();
    }
    $this->makeLive($contact_id, (int) $address['id'], $type);
  }

  /**
   * Writes an Address to every profile its profile_id holds.
   */
  protected function updateLinkedProfiles(array $address): void {
    $ids = self::linkedIds($address[self::ADDRESS_LINK] ?? NULL);
    if (!$ids) {
      return;
    }
    foreach ($this->entityTypeManager->getStorage('profile')->loadMultiple($ids) as $profile) {
      $this->saveAddressOntoProfile($profile, $address);
    }
  }

  /**
   * Deletes the profiles an Address links, as staff archived or deleted it.
   *
   * A profile another Address under Billing or Delivery still links to
   * stays, of whichever contact: one address-book profile can be a company's
   * billing address and the buyer's delivery address. A deleted profile's id
   * leaves every other Address holding it; the Address itself, when it still
   * exists, loses its ids.
   */
  protected function deleteLinkedProfiles(array $address, bool $unlink): void {
    $ids = self::linkedIds($address[self::ADDRESS_LINK] ?? NULL);
    if (!$ids) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('profile');
    foreach ($ids as $profile_id) {
      $still_linked = \Civi\Api4\Address::get(FALSE)
        ->selectRowCount()
        ->addWhere('location_type_id:name', 'IN', array_keys(self::ROLE_ARCHIVES))
        ->addWhere('id', '!=', (int) $address['id'])
        ->addWhere(self::ADDRESS_LINK, 'CONTAINS', $profile_id)
        ->execute()
        ->count();
      $profile = $still_linked ? NULL : $storage->load($profile_id);
      if ($profile) {
        $profile->delete();
        $this->unlinkProfile($profile_id, (int) $address['id']);
      }
    }
    if ($unlink) {
      \Civi\Api4\Address::update(FALSE)
        ->addWhere('id', '=', $address['id'])
        ->addValue(self::ADDRESS_LINK, NULL)
        ->execute();
    }
  }

  /**
   * Removes a deleted profile's id from every Address but one holding it.
   */
  protected function unlinkProfile(int $profile_id, int $except_address_id): void {
    $addresses = \Civi\Api4\Address::get(FALSE)
      ->addSelect('id', self::ADDRESS_LINK)
      ->addWhere(self::ADDRESS_LINK, 'CONTAINS', $profile_id)
      ->addWhere('id', '!=', $except_address_id)
      ->execute();
    foreach ($addresses as $address) {
      $ids = array_values(array_diff(self::linkedIds($address[self::ADDRESS_LINK] ?? NULL), [$profile_id]));
      \Civi\Api4\Address::update(FALSE)
        ->addWhere('id', '=', $address['id'])
        ->addValue(self::ADDRESS_LINK, $ids ?: NULL)
        ->execute();
    }
  }

  /**
   * Puts a CiviCRM Address onto a profile and saves it.
   *
   * Dispatches CommerceCivicrmEvents::ADDRESS_TO_PROFILE before the save, so
   * site code can fill fields from the street line. A profile the Address
   * leaves unchanged is not saved unless $always; one left without a
   * country is never saved.
   *
   * @return bool
   *   TRUE when the profile was saved.
   */
  protected function saveAddressOntoProfile(ProfileInterface $profile, array $crm_address, bool $always = FALSE): bool {
    if (!$this->putAddressOntoProfile($profile, $crm_address, $always)) {
      return FALSE;
    }
    $profile->save();
    return TRUE;
  }

  /**
   * Puts a CiviCRM Address onto a profile, without saving it.
   *
   * As saveAddressOntoProfile(): CommerceCivicrmEvents::ADDRESS_TO_PROFILE
   * dispatched, a profile the Address leaves unchanged left alone unless
   * $always, one that would be left without a country never changed.
   *
   * @return bool
   *   TRUE when the profile took the Address.
   */
  protected function putAddressOntoProfile(ProfileInterface $profile, array $crm_address, bool $always = FALSE): bool {
    if (!$profile->hasField('address')) {
      return FALSE;
    }
    $item = $this->addressOf($profile);
    $new_item = self::crmAddressOntoProfileAddress($item, $crm_address);
    if (trim((string) ($new_item['country_code'] ?? '')) === '') {
      return FALSE;
    }
    if (!$always && $new_item == $item) {
      return FALSE;
    }
    $profile->set('address', $new_item);
    $this->eventDispatcher->dispatch(new ProfileAddressEvent($profile, $crm_address), CommerceCivicrmEvents::ADDRESS_TO_PROFILE);
    return TRUE;
  }

  /**
   * A user account's published address-book profile with an address.
   */
  protected function addressBookProfileWithAddress(int $uid, array $crm_address): ?ProfileInterface {
    $storage = $this->entityTypeManager->getStorage('profile');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'customer')
      ->condition('uid', $uid)
      ->condition('status', TRUE)
      ->execute();
    foreach ($storage->loadMultiple($ids) as $profile) {
      if (self::sameAddress(self::crmAddressFromProfileAddress($this->addressOf($profile)), $crm_address)) {
        return $profile;
      }
    }
    return NULL;
  }

  /**
   * The WS user account of a CiviCRM contact.
   */
  protected function userOf(int $contact_id): ?UserInterface {
    $storage = $this->entityTypeManager->getStorage('user');
    foreach ($this->userIdsOf($contact_id) as $uid) {
      $user = $storage->load($uid);
      if ($user instanceof UserInterface) {
        return $user;
      }
    }
    return NULL;
  }

  /**
   * The CiviCRM contact a WS user account is linked to (civicrm_uf_match).
   */
  protected function contactIdOfUser(int $uid): ?int {
    $contact_id = \Civi\Api4\UFMatch::get(FALSE)
      ->addSelect('contact_id')
      ->addWhere('uf_id', '=', $uid)
      ->execute()
      ->first()['contact_id'] ?? NULL;
    return $contact_id ? (int) $contact_id : NULL;
  }

  /**
   * A CiviCRM contact's e-mail records, oldest first.
   */
  protected function emailRecords(int $contact_id): array {
    return $this->emailQuery()
      ->addWhere('contact_id', '=', $contact_id)
      ->addOrderBy('id')
      ->execute()
      ->getArrayCopy();
  }

  /**
   * One CiviCRM e-mail record; NULL when it does not exist.
   */
  protected function emailRecord(int $email_id): ?array {
    return $this->emailQuery()->addWhere('id', '=', $email_id)->execute()->first();
  }

  /**
   * An Email API4 query selecting what the synchronisation reads.
   *
   * @return \Civi\Api4\Generic\AbstractGetAction
   *   The query, without conditions.
   */
  protected function emailQuery() {
    return \Civi\Api4\Email::get(FALSE)
      ->addSelect('id', 'contact_id', 'email', 'location_type_id:name', 'is_primary', 'is_bulkmail');
  }

  /**
   * Writes the plan of billingEmailPlan() for a contact.
   *
   * The record used first, so the primary flag it takes leaves the archived
   * records before they are written.
   */
  protected function applyBillingEmailPlan(int $contact_id, array $plan): void {
    if ($plan['target'] === NULL) {
      \Civi\Api4\Email::create(FALSE)
        ->setValues(['contact_id' => $contact_id] + $plan['values'])
        ->execute();
    }
    elseif ($plan['values']) {
      \Civi\Api4\Email::update(FALSE)
        ->addWhere('id', '=', $plan['target'])
        ->setValues($plan['values'])
        ->execute();
    }
    foreach ($plan['archive'] as $email_id) {
      \Civi\Api4\Email::update(FALSE)
        ->addWhere('id', '=', $email_id)
        ->setValues([
          'location_type_id:name' => self::ROLE_ARCHIVES['Billing'],
          'is_primary' => FALSE,
          'is_bulkmail' => FALSE,
        ])
        ->execute();
    }
  }

  /**
   * Writes the plan of deliveryPhonePlan() or deliveryEmailPlan().
   *
   * The record used first, so the primary flag it takes leaves the archived
   * records before they are written. Its writes carry the contact: CiviCRM
   * clears the bulk-mail flag on the contact's other e-mails only then.
   *
   * @param string $api
   *   The API4 entity class, \Civi\Api4\Phone or \Civi\Api4\Email.
   * @param int $contact_id
   *   The contact.
   * @param array $plan
   *   The plan.
   * @param array $archive_values
   *   Further values written on an archived record.
   */
  protected function applyDeliveryPlan(string $api, int $contact_id, array $plan, array $archive_values): void {
    if ($plan['target'] === NULL) {
      $api::create(FALSE)
        ->setValues(['contact_id' => $contact_id] + $plan['values'])
        ->execute();
    }
    elseif ($plan['values']) {
      $api::update(FALSE)
        ->addWhere('id', '=', $plan['target'])
        ->setValues(['contact_id' => $contact_id] + $plan['values'])
        ->execute();
    }
    foreach ($plan['archive'] as $id) {
      $api::update(FALSE)
        ->addWhere('id', '=', $id)
        ->setValues(['location_type_id:name' => self::ROLE_ARCHIVES['Delivery']] + $archive_values)
        ->execute();
    }
  }

  /**
   * Writes a WS user account's e-mail to its uf_name, in lower case.
   */
  protected function writeUfName(int $uid, string $email): void {
    $email = self::normalisedEmail($email);
    $match = \Civi\Api4\UFMatch::get(FALSE)
      ->addSelect('id', 'uf_name')
      ->addWhere('uf_id', '=', $uid)
      ->execute()
      ->first();
    if ($match && $match['uf_name'] !== $email) {
      \Civi\Api4\UFMatch::update(FALSE)
        ->addWhere('id', '=', $match['id'])
        ->addValue('uf_name', $email)
        ->execute();
    }
  }

  /**
   * The number of live records of an e-mail on contacts other than one.
   *
   * Records under an archive location type, and trashed contacts, do not
   * count.
   */
  protected function liveEmailCount(string $email, ?int $except_contact_id, ?int $except_email_id = NULL): int {
    $query = \Civi\Api4\Email::get(FALSE)
      ->selectRowCount()
      ->addWhere('email', '=', self::normalisedEmail($email))
      ->addWhere('location_type_id:name', 'NOT IN', self::ARCHIVE_TYPES)
      ->addWhere('contact_id.is_deleted', '=', FALSE);
    if ($except_contact_id) {
      $query->addWhere('contact_id', '!=', $except_contact_id);
    }
    if ($except_email_id) {
      $query->addWhere('id', '!=', $except_email_id);
    }
    return $query->execute()->count();
  }

  /**
   * The number of a contact's records under Billing other than one.
   */
  protected function otherBillingEmailCount(int $contact_id, int $except_email_id): int {
    return \Civi\Api4\Email::get(FALSE)
      ->selectRowCount()
      ->addWhere('contact_id', '=', $contact_id)
      ->addWhere('location_type_id:name', '=', 'Billing')
      ->addWhere('id', '!=', $except_email_id)
      ->execute()
      ->count();
  }

  /**
   * Whether a WS user account other than the given ones has an e-mail.
   */
  protected function emailUsedByOtherAccount(string $email, array $uids): bool {
    $query = $this->entityTypeManager->getStorage('user')->getQuery()
      ->accessCheck(FALSE)
      ->condition('mail', self::normalisedEmail($email));
    if ($uids) {
      $query->condition('uid', $uids, 'NOT IN');
    }
    return (bool) $query->count()->execute();
  }

  /**
   * Why an e-mail cannot be the Billing e-mail of a WS user account's contact.
   *
   * @return string|null
   *   The message; NULL when nothing refuses it.
   */
  protected function billingEmailRefusal(string $email, int $contact_id, array $uids, ?int $email_id = NULL): ?string {
    if ($this->emailUsedByOtherAccount($email, $uids)) {
      return (string) $this->t('@email is the e-mail of another webshop user account, so it cannot be the Billing e-mail of this contact.', ['@email' => $email]);
    }
    if ($this->liveEmailCount($email, $contact_id, $email_id) > 0) {
      return (string) $this->t('@email is a live e-mail of another contact, so it cannot be the Billing e-mail of this contact.', ['@email' => $email]);
    }
    return NULL;
  }

  /**
   * Why the only Billing e-mail of a WS user account's contact stays.
   */
  protected function onlyBillingEmailRefusal(): string {
    return (string) $this->t('This contact has a webshop user account, whose e-mail is its Billing e-mail: add a new Billing e-mail before moving or deleting this one.');
  }

  /**
   * CiviCRM location type names by id.
   */
  protected function locationTypeNames(): array {
    return $this->locationTypeNames ??= \Civi\Api4\LocationType::get(FALSE)
      ->addSelect('id', 'name')
      ->execute()
      ->column('name', 'id');
  }

  /**
   * An Address API4 query selecting what the synchronisation reads.
   *
   * @return \Civi\Api4\Generic\AbstractGetAction
   *   The query, without conditions.
   */
  protected function addressQuery() {
    return \Civi\Api4\Address::get(FALSE)
      ->addSelect('id', 'contact_id', 'location_type_id:name', 'is_primary', 'is_billing')
      ->addSelect('street_address', 'city', 'postal_code', 'country_id:name', self::ADDRESS_LINK);
  }

  /**
   * Runs writes under the loop guard, restoring it afterwards.
   */
  protected function asWriter(callable $write): void {
    $writing = $this->writing;
    $this->writing = TRUE;
    try {
      $write();
    }
    finally {
      $this->writing = $writing;
    }
  }

  /**
   * Address values to write: a country the profile lacks is not written.
   */
  protected static function crmWriteValues(array $values): array {
    if (($values['country_id:name'] ?? '') === '') {
      unset($values['country_id:name']);
    }
    return $values;
  }

}
