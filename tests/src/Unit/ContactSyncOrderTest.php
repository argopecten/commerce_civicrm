<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\BillingOrganizationEvent;
use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\ContactNamesEvent;
use Drupal\commerce_civicrm\Event\DeliveryDetailsEvent;
use Drupal\commerce_civicrm\Event\RelationshipsEvent;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what a placed order records on its profiles and writes to CiviCRM.
 *
 * The contacts the profiles record, the recipients' contacts, the names, the
 * delivery phone and e-mail, the relationships and the company.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ContactSyncOrderTest extends ContactSyncTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual', 'first_name' => 'Anna', 'last_name' => 'Kiss'],
    ]);
    FakeCivicrm::table('Phone', []);
    FakeCivicrm::table('Email', []);
    FakeCivicrm::table('Address', []);
  }

  /**
   * The contact a profile records.
   */
  protected function recorded(int $profile_id): mixed {
    return $this->stateOf($this->profiles[$profile_id])['fields'][ContactSync::FIELD] ?? NULL;
  }

  /**
   * @legacy-covers ::recordDeliveryContact
   * @legacy-covers ::deliveryContactId
   * @legacy-covers ::buyerContactId
   * @legacy-covers ::setRecordedContact
   * @legacy-covers ::recordedContactId
   * @legacy-covers ::addressOf
   */
  public function testRecordDeliveryContact(): void {
    $billing = $this->profile(1, ['address' => self::address()]);
    $same_name = $this->profile(2, ['address' => self::address('Anna', 'Kiss', ['locality' => 'Szeged'])]);
    $other_name = $this->profile(3, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 5]);
    $sync = $this->contactSync();

    $this->assertTrue($sync->recordDeliveryContact($same_name, $this->order($billing)));
    $this->assertSame(5, $this->recorded(2));
    $this->assertFalse($sync->recordDeliveryContact($same_name, $this->order($billing)));

    // Another name: no contact; then nothing changes.
    $this->assertTrue($sync->recordDeliveryContact($other_name, $this->order($billing)));
    $this->assertNull($this->recorded(3));
    $this->assertFalse($sync->recordDeliveryContact($other_name, $this->order($billing)));

    // No billing profile, no customer, an anonymous one, no contact: none.
    $this->assertTrue($sync->recordDeliveryContact($same_name, $this->order(NULL)));
    $this->assertNull($this->recorded(2));
    $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->assertTrue($sync->recordDeliveryContact($this->profiles[2], $this->order($billing, [], NULL)));
    $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->assertTrue($sync->recordDeliveryContact($this->profiles[2], $this->order($billing, [], $this->user(0, ''))));
    $this->buyerContactId = NULL;
    $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->assertTrue($this->contactSync()->recordDeliveryContact($this->profiles[2], $this->order($billing)));
    $this->assertSame([], $this->log);
  }

  /**
   * @legacy-covers ::recordDeliveryContact
   * @legacy-covers ::isEnabled
   */
  public function testRecordDeliveryContactNotApplicable(): void {
    $billing = $this->profile(1, ['address' => self::address()]);
    $without_field = $this->profile(2, ['address' => self::address()], ['has' => ['address']]);
    $this->assertFalse($this->contactSync()->recordDeliveryContact($without_field, $this->order($billing)));

    $this->enabled = FALSE;
    $this->assertFalse($this->contactSync()->recordDeliveryContact($this->profile(3, ['address' => self::address()]), $this->order($billing)));
  }

  /**
   * @legacy-covers ::recordOrderContacts
   * @legacy-covers ::recordOnAddressBookCopy
   * @legacy-covers ::recipientContactId
   * @legacy-covers ::buyerRecipients
   * @legacy-covers ::createRecipientContact
   * @legacy-covers ::writeNamesToCrm
   */
  public function testRecordOrderContacts(): void {
    $billing = $this->profile(1, ['address' => self::address()], ['uid' => NULL, 'data' => ['address_book_profile_id' => 11]]);
    $this->profile(11, ['address' => self::address()]);
    $same_name = $this->profile(2, ['address' => self::address()], ['uid' => NULL]);
    $kept_recipient = $this->profile(3, ['address' => self::address('Éva', 'Nagy')], ['uid' => NULL]);
    $earlier_recipient = $this->profile(4, ['address' => self::address('Zoltán', 'Kovács')], ['uid' => NULL]);
    $new_recipient = $this->profile(5, ['address' => self::address('Péter', 'Tóth')], ['uid' => NULL]);
    $new_recipient_again = $this->profile(6, ['address' => self::address('Péter', 'Tóth', ['locality' => 'Pécs'])], ['uid' => NULL]);
    $without_field = $this->profile(7, ['address' => self::address('Ida', 'Fehér')], ['uid' => NULL, 'has' => ['address']]);
    // The buyer's address book: a recipient, and the buyer's own entry.
    $this->profile(12, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30]);
    $this->profile(13, ['address' => self::address(), ContactSync::FIELD => 5]);
    // An earlier order's shipping profiles: a recipient, and one recording
    // no contact.
    $this->profile(14, ['address' => self::address('Zoltán', 'Kovács'), ContactSync::FIELD => 31], ['uid' => NULL]);
    $this->profile(15, ['address' => self::address('Zoltán', 'Kovács')], ['uid' => NULL, 'has' => ['address']]);
    $this->orderIds = [40 => 40];
    $this->shipmentEntities = [
      80 => $this->shipment($this->profiles[14]),
      81 => $this->shipment($this->profiles[15]),
      82 => $this->shipment(NULL),
    ];

    $this->contactSync()->recordOrderContacts($this->order($billing, [$same_name, $kept_recipient, $earlier_recipient, $new_recipient, $new_recipient_again, $without_field, NULL]));

    $this->assertSame(5, $this->recorded(1));
    $this->assertSame(5, $this->recorded(11));
    $this->assertSame(['address'], $this->stateOf($this->profiles[11])['compared_fields']);
    $this->assertSame(5, $this->recorded(2));
    $this->assertSame(30, $this->recorded(3));
    $this->assertSame(31, $this->recorded(4));
    $this->assertSame(6, $this->recorded(5));
    $this->assertSame(6, $this->recorded(6));
    $this->assertNull($this->recorded(7));
    $this->assertSame(['save profile 1', 'save profile 11', 'save profile 2', 'save profile 3', 'save profile 4', 'save profile 5', 'save profile 6'], $this->log);

    // One new contact, for the first profile in its name, with its names.
    $this->assertSame(['first_name' => 'Péter', 'last_name' => 'Tóth', 'contact_type' => 'Individual', 'id' => 6], FakeCivicrm::rows('Contact')[6]);
    $this->assertSame(['Contact.create', 'Contact.update', 'Contact.update'], FakeCivicrm::callNames());
    $this->assertSame(6, FakeCivicrm::calls('Contact', 'update')[0]->whereValue('id'));
    $this->assertSame(5, FakeCivicrm::calls('Contact', 'update')[1]->whereValue('id'));
    $this->assertSame(['first_name' => 'Anna', 'last_name' => 'Kiss'], FakeCivicrm::calls('Contact', 'update')[1]->values());
    $this->assertCount(2, $this->eventsOf(CommerceCivicrmEvents::CONTACT_NAMES_TO_CRM));

    // The shipments as the delivery details and relationships see them.
    $shipments = $this->eventsOf(CommerceCivicrmEvents::DELIVERY_DETAILS_TO_CRM)[0]->getShipments();
    $this->assertSame([5, 30, 31, 6, 6], array_column($shipments, 'contact_id'));
    $this->assertSame($same_name, $shipments[0]['profile']);
    $this->assertCount(1, $this->eventsOf(CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM));
    $this->assertCount(1, $this->eventsOf(CommerceCivicrmEvents::BILLING_ORGANIZATION));
  }

  /**
   * @legacy-covers ::recordOrderContacts
   * @legacy-covers ::recordOnAddressBookCopy
   * @legacy-covers ::buyerRecipients
   */
  public function testRecordOrderContactsWithoutChanges(): void {
    // Recorded already; the address-book profile gone, without the field,
    // or no longer a copy.
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5], ['data' => ['address_book_profile_id' => 11]]);
    $this->profile(12, ['address' => self::address()], ['has' => ['address']]);
    $this->profile(13, ['address' => self::address()], ['equal' => FALSE]);
    $this->profile(14, ['address' => self::address(), ContactSync::FIELD => 5]);
    $shipping = [
      $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5], ['data' => ['address_book_profile_id' => 12]]),
      $this->profile(3, ['address' => self::address(), ContactSync::FIELD => 5], ['data' => ['address_book_profile_id' => 13]]),
      $this->profile(4, ['address' => self::address(), ContactSync::FIELD => 5], ['data' => ['address_book_profile_id' => 14]]),
    ];
    $this->contactSync()->recordOrderContacts($this->order($billing, $shipping));
    $this->assertSame([], $this->log);

    // No shipments field; a recipient without the commerce_shipment type.
    $this->shipmentType = FALSE;
    $this->contactSync()->recordOrderContacts($this->order($billing, NULL));
    $this->contactSync()->recordOrderContacts($this->order($billing, [$this->profile(5, ['address' => self::address('Éva', 'Nagy')], ['uid' => NULL])]));
    $this->assertSame(6, $this->recorded(5));
  }

  /**
   * @legacy-covers ::recordOrderContacts
   * @legacy-covers ::createRecipientContact
   */
  public function testRecordOrderContactsWithoutBuyerOrRecipientContact(): void {
    // A recipient profile without a name; CiviCRM not started; refused.
    $billing = $this->profile(1, ['address' => self::address()]);
    $nameless = $this->profile(2, ['address' => self::address('', '')], ['uid' => NULL]);
    $named = $this->profile(3, ['address' => self::address('Éva', 'Nagy')], ['uid' => NULL]);
    $this->contactSync()->recordOrderContacts($this->order($billing, [$nameless]));
    $this->assertNull($this->recorded(2));

    FakeCivicrm::on('Contact', 'create', new \CRM_Core_Exception('refused'));
    $this->contactSync()->recordOrderContacts($this->order($billing, [$named]));
    $this->assertNull($this->recorded(3));
    $this->assertSame(['Creating the CiviCRM contact of the recipient on profile 3 failed: refused'], $this->logger->messages('error'));

    $this->initialized = FALSE;
    $this->contactSync()->recordOrderContacts($this->order($billing, [$named]));
    $this->assertNull($this->recorded(3));

    // The buyer without a contact: nothing recorded, nothing written.
    $this->buyerContactId = NULL;
    $this->initialized = TRUE;
    $this->events = [];
    FakeCivicrm::$actions = [];
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->contactSync()->recordOrderContacts($this->order($billing, [$named]));
    $this->assertNull($this->recorded(1));
    $this->assertNull($this->recorded(3));
    $this->assertSame([], $this->eventsOf(CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM));
    $this->assertSame([], $this->eventsOf(CommerceCivicrmEvents::BILLING_ORGANIZATION));
    $this->assertSame([], FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::recordOrderContacts
   */
  public function testRecordOrderContactsNotApplicable(): void {
    $this->contactSync()->recordOrderContacts($this->order(NULL));
    $this->contactSync()->recordOrderContacts($this->order($this->profile(1, ['address' => self::address()], ['has' => ['address']])));
    $this->enabled = FALSE;
    $this->contactSync()->recordOrderContacts($this->order($this->profile(2, ['address' => self::address()])));
    $this->assertSame([], $this->events);
    $this->assertSame([], $this->log);
  }

  /**
   * @legacy-covers ::recordOrderContacts
   */
  public function testRecordOrderContactsFails(): void {
    $failing = $this->createMock(ProfileInterface::class);
    $failing->method('hasField')->willReturn(TRUE);
    $failing->method('get')->willThrowException(new \RuntimeException('no field storage'));
    $this->contactSync()->recordOrderContacts($this->order($failing));
    $this->assertSame(['Recording the CiviCRM contact on the profiles of order 42 failed: no field storage'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::writeNamesToCrm
   */
  public function testWriteNamesToCrm(): void {
    $this->dispatcher->addListener(CommerceCivicrmEvents::CONTACT_NAMES_TO_CRM, static function (ContactNamesEvent $event): void {
      $event->setContactValue('prefix_id:label', 'Dr.');
    });
    $profile = $this->profile(1, ['address' => self::address('Anna', '')]);
    $sync = $this->contactSync();
    $sync->writeNamesToCrm($profile, 5);
    $this->assertSame(['first_name' => 'Anna', 'prefix_id:label' => 'Dr.'], FakeCivicrm::calls('Contact', 'update')[0]->values());

    // No name: nothing; CiviCRM refusing: logged.
    $sync->writeNamesToCrm($this->profile(2, ['address' => NULL]), 5);
    FakeCivicrm::on('Contact', 'update', new \CRM_Core_Exception('refused'));
    $sync->writeNamesToCrm($profile, 5);
    $this->assertSame(['Writing the names of profile 1 to CiviCRM contact 5 failed: refused'], $this->logger->messages('error'));
    $this->assertCount(2, $this->eventsOf(CommerceCivicrmEvents::CONTACT_NAMES_TO_CRM));

    // CiviCRM not started: the event, no write.
    $this->initialized = FALSE;
    $this->contactSync()->writeNamesToCrm($profile, 5);
    $this->assertCount(3, $this->eventsOf(CommerceCivicrmEvents::CONTACT_NAMES_TO_CRM));
    $this->assertCount(2, FakeCivicrm::calls('Contact', 'update'));
  }

  /**
   * Places an order to the buyer and twice to a recipient, with delivery details.
   */
  protected function placeWithDeliveryDetails(array $phones, ?string $email): void {
    // The recipient, kept in the buyer's address book.
    $this->profile(12, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30]);
    $this->dispatcher->addListener(CommerceCivicrmEvents::DELIVERY_DETAILS_TO_CRM, static function (DeliveryDetailsEvent $event) use ($phones, $email): void {
      foreach ($phones as $delta => $phone) {
        $event->setPhone($delta, $phone);
      }
      if ($email !== NULL) {
        $event->setDeliveryEmail($email);
      }
    });
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->contactSync()->recordOrderContacts($this->order($billing, [
      $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5]),
      $this->profile(3, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30], ['uid' => NULL]),
      $this->profile(4, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30], ['uid' => NULL]),
    ]));
  }

  /**
   * @legacy-covers ::writeDeliveryDetails
   * @legacy-covers ::applyDeliveryPlan
   * @legacy-covers ::emailQuery
   */
  public function testWriteDeliveryDetails(): void {
    FakeCivicrm::table('Phone', [
      ['id' => 1, 'contact_id' => 5, 'phone' => '+36 1 111 1111', 'location_type_id:name' => 'Delivery', 'is_primary' => TRUE],
      ['id' => 2, 'contact_id' => 30, 'phone' => '06 30 222 2222', 'location_type_id:name' => 'Archive_Delivery', 'is_primary' => FALSE],
      ['id' => 3, 'contact_id' => 30, 'phone' => '+36 70 999 9999', 'location_type_id:name' => 'Delivery', 'is_primary' => FALSE],
    ]);
    FakeCivicrm::table('Email', [
      ['id' => 1, 'contact_id' => 5, 'email' => 'old@example.com', 'location_type_id:name' => 'Delivery', 'is_primary' => FALSE, 'is_bulkmail' => TRUE],
    ]);

    $this->placeWithDeliveryDetails([
      0 => '+36 30 333 3333',
      1 => '06-30-222-2222',
      // The same contact again: its first phone counts.
      2 => '+36 20 444 4444',
    ], ' New@Example.com ');

    $phones = FakeCivicrm::rows('Phone');
    // The buyer: a new Delivery phone, primary; the old one archived.
    $this->assertSame(['contact_id' => 5, 'phone' => '+36 30 333 3333', 'location_type_id:name' => 'Delivery', 'is_primary' => TRUE, 'id' => 4], $phones[4]);
    $this->assertSame('Archive_Delivery', $phones[1]['location_type_id:name']);
    // The recipient: its archived record of the number back under Delivery.
    $this->assertSame('Delivery', $phones[2]['location_type_id:name']);
    $this->assertSame('Archive_Delivery', $phones[3]['location_type_id:name']);
    $this->assertSame(30, FakeCivicrm::calls('Phone', 'update')[1]->values()['contact_id']);
    // The buyer's delivery e-mail, bulk mail moved to it.
    $emails = FakeCivicrm::rows('Email');
    $this->assertSame(['contact_id' => 5, 'email' => 'new@example.com', 'location_type_id:name' => 'Delivery', 'is_bulkmail' => TRUE, 'id' => 2], $emails[2]);
    $this->assertSame(['location_type_id:name' => 'Archive_Delivery', 'is_bulkmail' => FALSE], array_intersect_key($emails[1], ['location_type_id:name' => 1, 'is_bulkmail' => 1]));
  }

  /**
   * @legacy-covers ::writeDeliveryDetails
   * @legacy-covers ::applyDeliveryPlan
   */
  public function testWriteDeliveryDetailsUnchanged(): void {
    FakeCivicrm::table('Phone', [
      ['id' => 1, 'contact_id' => 5, 'phone' => '+36 30 333 3333', 'location_type_id:name' => 'Delivery', 'is_primary' => TRUE],
    ]);
    FakeCivicrm::table('Email', [
      ['id' => 1, 'contact_id' => 5, 'email' => 'new@example.com', 'location_type_id:name' => 'Delivery', 'is_primary' => FALSE, 'is_bulkmail' => TRUE],
    ]);
    $this->placeWithDeliveryDetails([0 => '+36-30-333-3333'], 'new@example.com');
    $this->assertSame(['Contact.update', 'Phone.get', 'Email.get'], FakeCivicrm::callNames());
  }

  /**
   * @legacy-covers ::writeDeliveryDetails
   */
  public function testWriteDeliveryDetailsNothingToWrite(): void {
    // A phone without digits, a shipment recording no contact, an empty
    // e-mail: no read, no write.
    $this->dispatcher->addListener(CommerceCivicrmEvents::DELIVERY_DETAILS_TO_CRM, static function (DeliveryDetailsEvent $event): void {
      $event->setPhone(0, 'n/a');
      $event->setPhone(1, '+36 30 333 3333');
      $event->setDeliveryEmail(' ');
    });
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->contactSync()->recordOrderContacts($this->order($billing, [
      $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5]),
      $this->profile(3, ['address' => self::address('', '')], ['uid' => NULL]),
    ]));
    $this->assertSame(['Contact.update'], FakeCivicrm::callNames());
  }

  /**
   * @legacy-covers ::writeDeliveryDetails
   */
  public function testWriteDeliveryDetailsWithoutCivicrmOrRefused(): void {
    FakeCivicrm::on('Phone', 'get', new \CRM_Core_Exception('no phones'));
    FakeCivicrm::on('Email', 'get', new \CRM_Core_Exception('no e-mails'));
    $this->placeWithDeliveryDetails([0 => '+36 30 333 3333'], 'new@example.com');
    $this->assertSame([
      'Writing the delivery phone of order 42 to CiviCRM contact 5 failed: no phones',
      'Writing the delivery e-mail of order 42 to CiviCRM contact 5 failed: no e-mails',
    ], $this->logger->messages('error'));

    $this->initialized = FALSE;
    FakeCivicrm::$actions = [];
    $this->placeWithDeliveryDetails([0 => '+36 30 333 3333'], 'new@example.com');
    $this->assertSame([], FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::writeRelationships
   * @legacy-covers ::asWriter
   */
  public function testWriteRelationships(): void {
    $this->dispatcher->addListener(CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM, static function (RelationshipsEvent $event): void {
      foreach (array_keys($event->getShipments()) as $delta) {
        $event->setRelationshipType($delta, 'Gift giver of');
      }
      $event->setRelationshipType(9, 'Gift giver of');
      $event->endRelationship('Gift giver of', 40);
    });
    $this->profile(12, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30]);
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $sync = $this->contactSync();
    $sync->recordOrderContacts($this->order($billing, [
      $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5]),
      $this->profile(3, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30], ['uid' => NULL]),
    ]));

    $this->assertSame([['write', [[['Gift giver of', 5, 30]], [['Gift giver of', 5, 40]], date('Y-m-d')], TRUE]], $this->relationships);
    $this->assertFalse($sync->isWriting());
    $event = $this->eventsOf(CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM)[0];
    $this->assertSame(5, $event->getBuyerContactId());
  }

  /**
   * @legacy-covers ::writeRelationships
   */
  public function testWriteRelationshipsNoneNamed(): void {
    // The buyer's own shipment is no relationship.
    $this->dispatcher->addListener(CommerceCivicrmEvents::RELATIONSHIPS_TO_CRM, static function (RelationshipsEvent $event): void {
      $event->setRelationshipType(0, 'Gift giver of');
    });
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->contactSync()->recordOrderContacts($this->order($billing, [$this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5])]));
    $this->assertSame([], $this->relationships);
  }

  /**
   * Names a company on billing profiles: tax number 12345676-1-42.
   */
  protected function nameCompany(?array $registered = NULL, string $relationship_type = 'Employee of'): void {
    $this->dispatcher->addListener(CommerceCivicrmEvents::BILLING_ORGANIZATION, static function (BillingOrganizationEvent $event) use ($registered, $relationship_type): void {
      $event->setCompany('Minta Kft.', '12345676-1-42');
      $event->setTaxNumberField('Company.tax_number');
      $event->setMatchKeys(['12345676', 'HU12345676']);
      $event->setRelationshipType($relationship_type);
      if ($registered !== NULL && $event->wantsRegisteredAddress()) {
        $event->setRegisteredAddress($registered);
      }
    });
  }

  /**
   * Places an order whose billing profile names the company.
   */
  protected function placeCompanyOrder(): void {
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->contactSync()->recordOrderContacts($this->order($billing));
  }

  /**
   * @legacy-covers ::writeBillingOrganization
   * @legacy-covers ::billingOrganization
   * @legacy-covers ::resolveOrganization
   * @legacy-covers ::organizationsByTaxNumber
   * @legacy-covers ::organizationRows
   * @legacy-covers ::writeCompanyToOrganization
   * @legacy-covers ::writeMainAddress
   * @legacy-covers ::crmWriteValues
   */
  public function testCompanyFoundByTaxNumber(): void {
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual'],
      ['id' => 20, 'contact_type' => 'Organization', 'organization_name' => 'Minta Bt.', 'Company.tax_number' => 'HU12345676', 'modified_date' => '2026-01-01 10:00:00'],
      ['id' => 21, 'contact_type' => 'Organization', 'organization_name' => 'Minta Kft.', 'Company.tax_number' => '87654321-1-42', 'modified_date' => '2026-02-01 10:00:00'],
    ]);
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 20, 'Main', ['street_address' => 'Régi utca 2.']),
      self::crmAddress(71, 20, 'Main'),
    ]);
    $this->nameCompany(['country_id:name' => '', 'postal_code' => '1011', 'city' => 'Budapest', 'street_address' => 'Fő utca 1.', 'supplemental_address_1' => 'x']);

    $this->placeCompanyOrder();

    $contacts = FakeCivicrm::rows('Contact');
    $this->assertSame('Minta Kft.', $contacts[20]['organization_name']);
    $this->assertSame('12345676-1-42', $contacts[20]['Company.tax_number']);
    $this->assertSame([[['Company.tax_number', 'LIKE', '12345676%'], ['Company.tax_number', 'LIKE', 'HU12345676%']]], array_map(static fn (array $clause): array => array_slice($clause, 1), FakeCivicrm::calls('Contact', 'get')[0]->argumentsOf('addClause')));
    // The registered address on the Main Address with the lowest id; no
    // country written for none given.
    $addresses = FakeCivicrm::rows('Address');
    $this->assertSame('Fő utca 1.', $addresses[70]['street_address']);
    $this->assertSame('HU', $addresses[70]['country_id:name']);
    $this->assertSame(['postal_code' => '1011', 'city' => 'Budapest', 'street_address' => 'Fő utca 1.'], FakeCivicrm::calls('Address', 'update')[0]->values());
    $this->assertSame([['relate', [20, 5, 'Employee of'], TRUE]], $this->relationships);
    $this->assertTrue($this->eventsOf(CommerceCivicrmEvents::BILLING_ORGANIZATION)[0]->wantsRegisteredAddress());
  }

  /**
   * @legacy-covers ::writeBillingOrganization
   * @legacy-covers ::organizationsByName
   * @legacy-covers ::writeCompanyToOrganization
   * @legacy-covers ::writeMainAddress
   */
  public function testCompanyFoundByName(): void {
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual'],
      ['id' => 22, 'contact_type' => 'Organization', 'organization_name' => 'Minta Kft.', 'Company.tax_number' => NULL],
    ]);
    FakeCivicrm::table('Address', [self::crmAddress(72, 22, 'Main')]);
    $this->nameCompany(['country_id:name' => 'HU', 'postal_code' => '1011', 'city' => 'Budapest', 'street_address' => 'Fő utca 1.'], '');

    $this->placeCompanyOrder();

    $this->assertSame('12345676-1-42', FakeCivicrm::rows('Contact')[22]['Company.tax_number']);
    $this->assertSame(['Company.tax_number' => '12345676-1-42'], FakeCivicrm::calls('Contact', 'update')[1]->values());
    // The Main Address holds the registered address: no write; no
    // relationship type named: none.
    $this->assertSame([], FakeCivicrm::calls('Address', 'update'));
    $this->assertSame([], $this->relationships);
  }

  /**
   * @legacy-covers ::writeBillingOrganization
   * @legacy-covers ::createOrganization
   * @legacy-covers ::writeMainAddress
   */
  public function testCompanyCreated(): void {
    $this->nameCompany(['country_id:name' => 'HU', 'postal_code' => '6720', 'city' => 'Szeged', 'street_address' => 'Kárász utca 3.']);
    $this->placeCompanyOrder();

    $this->assertSame(['contact_type' => 'Organization', 'organization_name' => 'Minta Kft.', 'Company.tax_number' => '12345676-1-42', 'id' => 6], FakeCivicrm::rows('Contact')[6]);
    $this->assertSame(['country_id:name' => 'HU', 'postal_code' => '6720', 'city' => 'Szeged', 'street_address' => 'Kárász utca 3.', 'contact_id' => 6, 'location_type_id:name' => 'Main', 'id' => 1], FakeCivicrm::rows('Address')[1]);
    $this->assertSame([['relate', [6, 5, 'Employee of'], TRUE]], $this->relationships);
  }

  /**
   * @legacy-covers ::writeBillingOrganization
   * @legacy-covers ::writeCompanyToOrganization
   */
  public function testCompanyUnchangedWithoutRegisteredAddress(): void {
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual'],
      ['id' => 20, 'contact_type' => 'Organization', 'organization_name' => 'Minta Kft.', 'Company.tax_number' => '12345676-1-42'],
    ]);
    $this->nameCompany();
    $this->placeCompanyOrder();
    $this->assertSame(['Contact.update', 'Contact.get', 'Contact.get'], FakeCivicrm::callNames());
    $this->assertSame([['relate', [20, 5, 'Employee of'], TRUE]], $this->relationships);
  }

  /**
   * @legacy-covers ::writeBillingOrganization
   * @legacy-covers ::resolveOrganization
   */
  public function testCompanyNotWritten(): void {
    // No company named.
    $this->placeCompanyOrder();
    $this->assertSame(['Contact.update'], FakeCivicrm::callNames());

    // A company, but the buyer has no contact.
    $this->nameCompany();
    $this->buyerContactId = NULL;
    $this->placeCompanyOrder();
    $this->assertCount(1, $this->eventsOf(CommerceCivicrmEvents::BILLING_ORGANIZATION));

    // CiviCRM not started.
    $this->buyerContactId = 5;
    $this->initialized = FALSE;
    $this->placeCompanyOrder();
    $this->assertCount(2, $this->eventsOf(CommerceCivicrmEvents::BILLING_ORGANIZATION));
    $this->assertSame(['Contact.update'], FakeCivicrm::callNames());

    // CiviCRM refusing.
    $this->initialized = TRUE;
    FakeCivicrm::on('Contact', 'get', new \CRM_Core_Exception('refused'));
    $this->placeCompanyOrder();
    $this->assertSame(['Writing the company of billing profile 1 to CiviCRM failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::resolveOrganization
   */
  public function testResolveOrganization(): void {
    FakeCivicrm::table('Contact', [
      ['id' => 20, 'contact_type' => 'Organization', 'organization_name' => 'Minta Kft.', 'Company.tax_number' => '12345676-1-42'],
    ]);
    $profile = $this->profile(1, ['address' => self::address()]);
    $sync = $this->contactSync();
    $this->assertNull($sync->resolveOrganization($sync->billingOrganization($profile)));

    $this->nameCompany();
    $event = $sync->billingOrganization($profile);
    $this->assertFalse($event->wantsRegisteredAddress());
    $this->assertSame(20, $sync->resolveOrganization($event));

    $this->initialized = FALSE;
    $this->assertNull($this->contactSync()->resolveOrganization($event));
  }

}
