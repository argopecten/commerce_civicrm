<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\BillingOrganizationEvent;
use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\ProfileAddressEvent;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the profiles written to the CiviCRM Addresses.
 *
 * A placed order's addresses, a renewal's profiles brought to the current
 * address, an address-book profile edited or deleted, the links added by
 * the install.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ContactSyncAddressesTest extends ContactSyncTestBase {

  /**
   * The street line of the profiles' address.
   */
  const STREET = 'Fő utca 1.';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual'],
      ['id' => 20, 'contact_type' => 'Organization', 'organization_name' => 'Minta Kft.', 'Company.tax_number' => '12345676-1-42'],
    ]);
    FakeCivicrm::table('Address', []);
    $this->addressLink();
  }

  /**
   * Some fields of an Address row, in the order asked.
   */
  protected function addressFields(int $id, array $fields = ['location_type_id:name', ContactSync::ADDRESS_LINK]): array {
    $row = FakeCivicrm::rows('Address')[$id];
    $selected = [];
    foreach ($fields as $field) {
      if (array_key_exists($field, $row)) {
        $selected[$field] = $row[$field];
      }
    }
    return $selected;
  }

  /**
   * @legacy-covers ::writeOrderAddresses
   * @legacy-covers ::writeProfileAddress
   * @legacy-covers ::addressContactId
   * @legacy-covers ::makeLive
   * @legacy-covers ::unlinkOtherContactsBilling
   * @legacy-covers ::addressQuery
   * @legacy-covers ::crmWriteValues
   */
  public function testBillingAddressOfAddressBookProfile(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', ['street_address' => 'Régi utca 2.']),
      self::crmAddress(71, 5, 'Archive_Billing', [ContactSync::ADDRESS_LINK => [11, 9]]),
      self::crmAddress(72, 5, 'Billing', ['is_primary' => TRUE, 'is_billing' => TRUE]),
      self::crmAddress(80, 6, 'Billing', [ContactSync::ADDRESS_LINK => [11, 12]]),
      self::crmAddress(81, 6, 'Archive_Billing', [ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(82, 6, 'Delivery', [ContactSync::ADDRESS_LINK => [11]]),
    ]);
    $billing = $this->profile(1, ['address' => self::address('Anna', 'Kiss', ['country_code' => '']), ContactSync::FIELD => 5], ['uid' => NULL, 'data' => ['address_book_profile_id' => 11]]);

    $this->contactSync()->writeOrderAddresses($this->order($billing, NULL));

    // The Address linking the address-book profile takes the address, under
    // Billing, keeping its links and its country; it is the live one now.
    $this->assertSame([
      'location_type_id:name' => 'Billing',
      'is_primary' => TRUE,
      'is_billing' => TRUE,
      'street_address' => self::STREET,
      'country_id:name' => 'HU',
      ContactSync::ADDRESS_LINK => [11, 9],
    ], $this->addressFields(71, ['location_type_id:name', 'is_primary', 'is_billing', 'street_address', 'country_id:name', ContactSync::ADDRESS_LINK]));
    $this->assertSame(['location_type_id:name' => 'Archive_Billing', 'is_billing' => FALSE], $this->addressFields(70, ['location_type_id:name', 'is_billing']));
    $this->assertSame(['location_type_id:name' => 'Archive_Billing', 'is_billing' => FALSE], $this->addressFields(72, ['location_type_id:name', 'is_billing']));
    // The other contact's billing Addresses no longer link it.
    $this->assertSame([ContactSync::ADDRESS_LINK => [12]], $this->addressFields(80, [ContactSync::ADDRESS_LINK]));
    $this->assertSame([ContactSync::ADDRESS_LINK => NULL], $this->addressFields(81, [ContactSync::ADDRESS_LINK]));
    $this->assertSame([ContactSync::ADDRESS_LINK => [11]], $this->addressFields(82, [ContactSync::ADDRESS_LINK]));
    $this->assertSame([], $this->log);
  }

  /**
   * @legacy-covers ::writeOrderAddresses
   * @legacy-covers ::writeProfileAddress
   * @legacy-covers ::makeLive
   */
  public function testNewDeliveryAddresses(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(73, 5, 'Delivery', ['street_address' => 'Kárász utca 3.', 'is_primary' => TRUE]),
      self::crmAddress(74, 5, 'Delivery', ['street_address' => 'Dóm tér 1.']),
    ]);
    $shipping = $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5], ['uid' => NULL, 'data' => ['address_book_profile_id' => 12]]);
    $kept_out = $this->profile(3, ['address' => self::address('Anna', 'Kiss', ['address_line1' => 'Tisza utca 5.']), ContactSync::FIELD => 5], ['uid' => NULL]);

    $this->contactSync()->writeOrderAddresses($this->order(NULL, [$shipping, $shipping, $kept_out, NULL]));

    $rows = FakeCivicrm::rows('Address');
    $this->assertCount(4, $rows);
    // The first new Address took the primary flag, then lost its role, and
    // the flag, to the second.
    $this->assertSame([
      'country_id:name' => 'HU',
      'postal_code' => '1011',
      'city' => 'Budapest',
      'street_address' => self::STREET,
      'location_type_id:name' => 'Archive_Delivery',
      'contact_id' => 5,
      ContactSync::ADDRESS_LINK => [12],
      'id' => 75,
      'is_primary' => TRUE,
      'is_billing' => FALSE,
    ], $rows[75]);
    $this->assertSame(['street_address' => 'Tisza utca 5.', 'location_type_id:name' => 'Delivery', 'is_primary' => TRUE], array_intersect_key($rows[76], ['street_address' => 1, 'location_type_id:name' => 1, 'is_primary' => 1]));
    // An address the customer did not keep in the address book links none.
    $this->assertArrayNotHasKey(ContactSync::ADDRESS_LINK, $rows[76]);
    $this->assertSame('Archive_Delivery', $rows[73]['location_type_id:name']);
    $this->assertSame('Archive_Delivery', $rows[74]['location_type_id:name']);
    // A delivery address never takes the billing flag.
    $this->assertSame([], array_filter(FakeCivicrm::calls('Address', 'update'), static fn ($call): bool => ($call->values()['is_billing'] ?? NULL) === TRUE));
  }

  /**
   * @legacy-covers ::writeOrderAddresses
   * @legacy-covers ::writeProfileAddress
   * @legacy-covers ::dropRecordedAddress
   */
  public function testRecordedAndSameContentAddresses(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(90, 30, 'Archive_Delivery', ['street_address' => 'Régi utca 2.']),
      self::crmAddress(91, 31, 'Delivery'),
      self::crmAddress(92, 31, 'Archive_Delivery'),
    ]);
    // A renewal's profile recording an Address; one with the content of a
    // live Address, which the archived one with the same content does not
    // take over.
    $recorded = $this->profile(4, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30], ['uid' => NULL, 'data' => [ContactSync::RECORDED_ADDRESS => 90, 'address_book_profile_id' => 14]]);
    $same_content = $this->profile(5, ['address' => self::address('Zoltán', 'Kovács'), ContactSync::FIELD => 31], ['uid' => NULL]);

    $this->contactSync()->writeOrderAddresses($this->order(NULL, [$recorded, $same_content]));

    $this->assertSame(['location_type_id:name' => 'Delivery', 'street_address' => self::STREET, ContactSync::ADDRESS_LINK => [14]], $this->addressFields(90, ['location_type_id:name', 'street_address', ContactSync::ADDRESS_LINK]));
    $this->assertSame(['location_type_id:name' => 'Delivery'], $this->addressFields(91, ['location_type_id:name']));
    $this->assertSame(['location_type_id:name' => 'Archive_Delivery'], $this->addressFields(92, ['location_type_id:name']));
    $this->assertCount(3, FakeCivicrm::rows('Address'));
    // The recorded Address leaves the profile, which is saved.
    $this->assertArrayNotHasKey(ContactSync::RECORDED_ADDRESS, $this->stateOf($recorded)['data']);
    $this->assertSame(['save profile 4'], $this->log);
  }

  /**
   * @legacy-covers ::writeOrderAddresses
   * @legacy-covers ::addressContactId
   * @legacy-covers ::writeProfileAddress
   */
  public function testCompanyBillingAddress(): void {
    $this->dispatcher->addListener(CommerceCivicrmEvents::BILLING_ORGANIZATION, static function (BillingOrganizationEvent $event): void {
      $event->setCompany('Minta Kft.', '12345676-1-42');
      $event->setTaxNumberField('Company.tax_number');
      $event->setMatchKeys(['12345676']);
    });
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5], ['uid' => NULL, 'data' => ['address_book_profile_id' => 11]]);
    $this->contactSync()->writeOrderAddresses($this->order($billing, NULL));

    $row = FakeCivicrm::rows('Address')[1];
    $this->assertSame([20, 'Billing', [11], TRUE], [$row['contact_id'], $row['location_type_id:name'], $row[ContactSync::ADDRESS_LINK], $row['is_billing']]);
  }

  /**
   * @legacy-covers ::writeOrderAddresses
   * @legacy-covers ::writeProfileAddress
   * @legacy-covers ::addressContactId
   */
  public function testOrderAddressesNotWritten(): void {
    $sync = $this->contactSync();
    // Profiles without the field, without a contact, without an address;
    // a company CiviCRM does not hold.
    $sync->writeOrderAddresses($this->order(
      $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5], ['has' => ['address']]),
      [
        $this->profile(2, ['address' => self::address()]),
        $this->profile(3, ['address' => self::address('Anna', 'Kiss', ['postal_code' => '', 'locality' => ' ', 'address_line1' => '']), ContactSync::FIELD => 5]),
      ],
    ));
    $this->dispatcher->addListener(CommerceCivicrmEvents::BILLING_ORGANIZATION, static function (BillingOrganizationEvent $event): void {
      $event->setCompany('Más Kft.', '99999999-1-42');
      $event->setTaxNumberField('Company.tax_number');
      $event->setMatchKeys(['99999999']);
    });
    $sync->writeOrderAddresses($this->order($this->profile(4, ['address' => self::address(), ContactSync::FIELD => 5])));
    $this->assertSame(['CustomField.get', 'Contact.get'], FakeCivicrm::callNames());

    // Profiles without the field; CiviCRM without the link field.
    $this->enabled = FALSE;
    $this->contactSync()->writeOrderAddresses($this->order($this->profile(5, ['address' => self::address(), ContactSync::FIELD => 5])));
    $this->enabled = TRUE;
    $this->addressLink(FALSE);
    $this->contactSync()->writeOrderAddresses($this->order($this->profile(5, ['address' => self::address(), ContactSync::FIELD => 5])));
    $this->assertSame([], FakeCivicrm::rows('Address'));
  }

  /**
   * @legacy-covers ::writeOrderAddresses
   * @legacy-covers ::dropRecordedAddress
   */
  public function testOrderAddressesFail(): void {
    FakeCivicrm::on('Address', 'get', new \CRM_Core_Exception('refused'));
    $billing = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5], ['data' => [ContactSync::RECORDED_ADDRESS => 70]]);
    $this->contactSync()->writeOrderAddresses($this->order($billing, NULL));
    $this->assertSame(['Writing the addresses of order 42 to CiviCRM failed: refused'], $this->logger->messages('error'));
    // The recorded Address leaves the profile all the same.
    $this->assertSame(['save profile 1'], $this->log);

    $failing = $this->createMock(ProfileInterface::class);
    $failing->method('hasField')->willReturn(FALSE);
    $failing->method('id')->willReturn(2);
    $failing->method('getData')->willReturn(70);
    $failing->method('save')->willThrowException(new \RuntimeException('locked'));
    $this->contactSync()->writeOrderAddresses($this->order($failing, NULL));
    $this->assertSame('Removing the recorded CiviCRM Address from profile 2 failed: locked', $this->logger->messages('error')[1]);
  }

  /**
   * @legacy-covers ::bringToCurrentAddress
   */
  public function testBringToAddressBookEntry(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', [ContactSync::ADDRESS_LINK => [99]]),
      self::crmAddress(75, 5, 'Billing', [ContactSync::ADDRESS_LINK => [12, 13, 11, 14]]),
    ]);
    $this->profile(11, ['address' => self::address('Anna', 'Kiss', ['locality' => 'Debrecen'])]);
    $this->profile(12, ['address' => self::address()], ['uid' => 8]);
    $this->profile(13, ['address' => self::address()], ['bundle' => 'shipping']);
    $profile = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5], ['uid' => NULL, 'data' => ['copy_to_address_book' => TRUE, ContactSync::RECORDED_ADDRESS => 70]]);

    $this->assertTrue($this->contactSync()->bringToCurrentAddress($profile, 'Billing', 7));
    $state = $this->stateOf($profile);
    $this->assertSame(11, $state['populated_from']);
    $this->assertSame('Debrecen', $state['fields']['address']['locality']);
    $this->assertSame(['address_book_profile_id' => 11], $state['data']);
    $this->assertSame([], $this->log);
  }

  /**
   * @legacy-covers ::bringToCurrentAddress
   * @legacy-covers ::putAddressOntoProfile
   */
  public function testBringToAddress(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(73, 5, 'Delivery', ['street_address' => 'Kárász utca 3.', 'city' => 'Szeged', 'postal_code' => '6720', 'country_id:name' => '', ContactSync::ADDRESS_LINK => [12]]),
    ]);
    $this->profile(12, ['address' => self::address()], ['uid' => 8]);
    $profile = $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5], ['uid' => NULL, 'data' => ['address_book_profile_id' => 3]]);

    $this->assertTrue($this->contactSync()->bringToCurrentAddress($profile, 'Delivery', 7));
    $state = $this->stateOf($profile);
    $this->assertSame(array_merge(self::address(), ['postal_code' => '6720', 'locality' => 'Szeged', 'address_line1' => 'Kárász utca 3.']), $state['fields']['address']);
    $this->assertSame([ContactSync::RECORDED_ADDRESS => 73], $state['data']);
    $event = $this->eventsOf(CommerceCivicrmEvents::ADDRESS_TO_PROFILE)[0];
    $this->assertInstanceOf(ProfileAddressEvent::class, $event);
    $this->assertSame('Kárász utca 3.', $event->getCrmAddress()['street_address']);
  }

  /**
   * @legacy-covers ::bringToCurrentAddress
   * @legacy-covers ::putAddressOntoProfile
   */
  public function testBringToCurrentAddressNot(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', ['country_id:name' => '']),
      self::crmAddress(73, 5, 'Delivery'),
    ]);
    $sync = $this->contactSync();
    // Not a role type; a profile recording no contact; a contact without a
    // live Address of the role.
    $this->assertFalse($sync->bringToCurrentAddress($this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]), 'Main', 7));
    $this->assertFalse($sync->bringToCurrentAddress($this->profile(2, ['address' => self::address()]), 'Delivery', 7));
    $this->assertFalse($sync->bringToCurrentAddress($this->profile(3, ['address' => self::address(), ContactSync::FIELD => 30]), 'Delivery', 7));
    // A profile without an address field; one that would be left without a
    // country.
    $this->assertFalse($sync->bringToCurrentAddress($this->profile(4, [ContactSync::FIELD => 5], ['has' => [ContactSync::FIELD]]), 'Delivery', 7));
    $no_country = $this->profile(5, ['address' => self::address('Anna', 'Kiss', ['country_code' => '']), ContactSync::FIELD => 5]);
    $this->assertFalse($sync->bringToCurrentAddress($no_country, 'Billing', 7));
    $this->assertSame([], $this->stateOf($no_country)['data']);

    // Profiles without the field; no link field; CiviCRM not started.
    $this->enabled = FALSE;
    $this->assertFalse($this->contactSync()->bringToCurrentAddress($no_country, 'Billing', 7));
    $this->enabled = TRUE;
    $this->initialized = FALSE;
    $this->assertFalse($this->contactSync()->bringToCurrentAddress($no_country, 'Billing', 7));
    $this->initialized = TRUE;
    $this->addressLink(FALSE);
    $this->assertFalse($this->contactSync()->bringToCurrentAddress($no_country, 'Billing', 7));

    // CiviCRM refusing.
    $this->addressLink();
    FakeCivicrm::on('Address', 'get', new \CRM_Core_Exception('refused'));
    $this->assertFalse($this->contactSync()->bringToCurrentAddress($no_country, 'Billing', 7));
    $this->assertSame(['Bringing a renewal profile to the current CiviCRM Billing address failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::recordAddressWithContent
   */
  public function testRecordAddressWithContent(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Archive_Billing'),
      self::crmAddress(71, 5, 'Billing', ['street_address' => 'Régi utca 2.']),
      self::crmAddress(72, 5, 'Main'),
    ]);
    $profile = $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $sync = $this->contactSync();
    $this->assertTrue($sync->recordAddressWithContent($profile, 'Billing'));
    $this->assertSame([ContactSync::RECORDED_ADDRESS => 70], $this->stateOf($profile)['data']);

    // No Address with the content; no address; no contact; not a role type.
    $this->assertFalse($sync->recordAddressWithContent($this->profile(2, ['address' => self::address('Anna', 'Kiss', ['locality' => 'Pécs']), ContactSync::FIELD => 5]), 'Billing'));
    $this->assertFalse($sync->recordAddressWithContent($this->profile(3, ['address' => NULL, ContactSync::FIELD => 5]), 'Billing'));
    $this->assertFalse($sync->recordAddressWithContent($this->profile(4, ['address' => self::address()]), 'Delivery'));
    $this->assertFalse($sync->recordAddressWithContent($profile, 'Archive'));
    $this->assertCount(2, FakeCivicrm::calls('Address', 'get'));

    $this->initialized = FALSE;
    $this->assertFalse($this->contactSync()->recordAddressWithContent($profile, 'Billing'));
    $this->initialized = TRUE;
    FakeCivicrm::on('Address', 'get', new \CRM_Core_Exception('refused'));
    $this->assertFalse($this->contactSync()->recordAddressWithContent($profile, 'Delivery'));
    $this->assertSame(['Finding the CiviCRM Delivery Address of a renewal profile failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::writeAddressBookEdit
   */
  public function testWriteAddressBookEdit(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', ['street_address' => 'Régi utca 2.', ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(71, 6, 'Archive_Delivery', ['postal_code' => '1012', ContactSync::ADDRESS_LINK => [12, 11]]),
      self::crmAddress(72, 5, 'Delivery', ['country_id:name' => '', ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(73, 5, 'Main', ['street_address' => 'Régi utca 2.', ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(74, 5, 'Billing', ['street_address' => 'Régi utca 2.', ContactSync::ADDRESS_LINK => [12]]),
    ]);
    // The edited profile has no country: none is written.
    $profile = $this->profile(11, ['address' => self::address('Anna', 'Kiss', ['country_code' => ''])]);
    $sync = $this->contactSync();
    $sync->writeAddressBookEdit($profile);

    $updates = FakeCivicrm::calls('Address', 'update');
    $this->assertSame([70, 71], array_map(static fn ($call) => $call->whereValue('id'), $updates));
    $this->assertSame(['postal_code' => '1011', 'city' => 'Budapest', 'street_address' => self::STREET], $updates[0]->values());
    $this->assertSame('Archive_Delivery', FakeCivicrm::rows('Address')[71]['location_type_id:name']);
    $this->assertSame('Régi utca 2.', FakeCivicrm::rows('Address')[73]['street_address']);
    $this->assertFalse($sync->isWriting());
  }

  /**
   * @legacy-covers ::writeAddressBookEdit
   */
  public function testWriteAddressBookEditNothing(): void {
    $sync = $this->contactSync();
    $sync->writeAddressBookEdit($this->profile(NULL, ['address' => self::address()]));
    $sync->writeAddressBookEdit($this->profile(11, ['address' => NULL]));
    $this->assertSame(['CustomField.get'], FakeCivicrm::callNames());

    FakeCivicrm::on('Address', 'get', new \CRM_Core_Exception('refused'));
    $sync->writeAddressBookEdit($this->profile(12, ['address' => self::address()]));
    $this->assertSame(['Writing address-book profile 12 to CiviCRM failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::onProfileDelete
   */
  public function testOnProfileDelete(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', ['is_billing' => TRUE, ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(71, 5, 'Delivery', [ContactSync::ADDRESS_LINK => [11, 12]]),
      self::crmAddress(72, 5, 'Billing', ['is_primary' => TRUE, ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(73, 5, 'Archive_Delivery', [ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(74, 5, 'Main', [ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(75, 5, 'Delivery', [ContactSync::ADDRESS_LINK => [12]]),
    ]);
    $this->contactSync()->onProfileDelete($this->profile(11, ['address' => self::address()]));

    $this->assertSame(['location_type_id:name' => 'Archive_Billing', 'is_billing' => FALSE, ContactSync::ADDRESS_LINK => NULL], $this->addressFields(70, ['location_type_id:name', 'is_billing', ContactSync::ADDRESS_LINK]));
    $this->assertSame(['location_type_id:name' => 'Delivery', ContactSync::ADDRESS_LINK => [12]], $this->addressFields(71));
    $this->assertSame(['location_type_id:name' => 'Billing', ContactSync::ADDRESS_LINK => NULL], $this->addressFields(72));
    $this->assertSame(['location_type_id:name' => 'Archive_Delivery', ContactSync::ADDRESS_LINK => NULL], $this->addressFields(73));
    $this->assertSame(['location_type_id:name' => 'Main', ContactSync::ADDRESS_LINK => NULL], $this->addressFields(74));
    $this->assertSame(['location_type_id:name' => 'Delivery', ContactSync::ADDRESS_LINK => [12]], $this->addressFields(75));
  }

  /**
   * @legacy-covers ::onProfileDelete
   */
  public function testOnProfileDeleteNothing(): void {
    $sync = $this->contactSync();
    // An order's profile, owned by no account; a profile never saved.
    $sync->onProfileDelete($this->profile(1, ['address' => self::address()], ['uid' => NULL]));
    $sync->onProfileDelete($this->profile(NULL, ['address' => self::address()]));
    $this->assertSame([], FakeCivicrm::$actions);

    FakeCivicrm::on('Address', 'get', new \CRM_Core_Exception('refused'));
    $sync->onProfileDelete($this->profile(11, ['address' => self::address()]));
    $this->assertSame(['Archiving the CiviCRM Addresses of deleted profile 11 failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::addAddressLinks
   * @legacy-covers ::addressLinkReady
   */
  public function testAddAddressLinks(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', [ContactSync::ADDRESS_LINK => [10, 11]]),
      self::crmAddress(71, 5, 'Delivery'),
    ]);
    $sync = $this->contactSync();
    $this->assertTrue($sync->addressLinkReady());

    $sync->addAddressLinks([70 => [11, '12'], 71 => [13], 99 => [14]]);

    $this->assertSame([ContactSync::ADDRESS_LINK => [10, 11, 12]], $this->addressFields(70, [ContactSync::ADDRESS_LINK]));
    $this->assertSame([ContactSync::ADDRESS_LINK => [13]], $this->addressFields(71, [ContactSync::ADDRESS_LINK]));
    $this->assertSame([['id', 'IN', [70, 71, 99]]], FakeCivicrm::calls('Address', 'get')[0]->where());
    $this->assertFalse($sync->isWriting());
    // The link field is looked up again afterwards.
    $this->assertTrue($sync->addressLinkReady());
    $this->assertCount(2, FakeCivicrm::calls('CustomField', 'get'));
  }

}
