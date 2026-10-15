<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\ContactNamesEvent;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a CiviCRM Address changed by staff reaching the address-book profiles.
 *
 * And the address-book profiles a new WS user account gets from its contact.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ContactSyncAddressChangesTest extends ContactSyncTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual', 'first_name' => 'Anna', 'last_name' => 'Kiss', 'prefix_id:label' => 'Dr.'],
      ['id' => 6, 'contact_type' => 'Individual', 'first_name' => 'Éva', 'last_name' => 'Nagy'],
    ]);
    FakeCivicrm::table('UFMatch', [
      ['id' => 1, 'uf_id' => 7, 'contact_id' => 5, 'uf_name' => 'anna@example.com'],
      ['id' => 2, 'uf_id' => 99, 'contact_id' => 6, 'uf_name' => 'gone@example.com'],
    ]);
    FakeCivicrm::table('Address', []);
    $this->user(7, 'anna@example.com');
    $this->addressLink();
  }

  /**
   * An Address row's location type and links.
   */
  protected function addressRow(int $id): array {
    $row = FakeCivicrm::rows('Address')[$id];
    return [$row['location_type_id:name'], $row[ContactSync::ADDRESS_LINK] ?? NULL];
  }

  /**
   * @legacy-covers ::afterAddressChange
   * @legacy-covers ::addressArrived
   * @legacy-covers ::saveAddressOntoProfile
   * @legacy-covers ::putAddressOntoProfile
   * @legacy-covers ::userOf
   * @legacy-covers ::makeLive
   */
  public function testCreatedWithLinkedProfiles(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', ['street_address' => 'Kárász utca 3.', ContactSync::ADDRESS_LINK => [11, 12, 13]]),
      self::crmAddress(71, 5, 'Billing', ['is_primary' => TRUE]),
    ]);
    $moved = $this->profile(11, ['address' => self::address()]);
    $this->profile(12, ['address' => self::address('Anna', 'Kiss', ['address_line1' => 'Kárász utca 3.'])]);

    $this->contactSync()->afterAddressChange('create', 70);

    $this->assertSame('Kárász utca 3.', $this->stateOf($moved)['fields']['address']['address_line1']);
    $this->assertSame(['save profile 11'], $this->log);
    $this->assertCount(1, $this->eventsOf(CommerceCivicrmEvents::ADDRESS_TO_PROFILE));
    $this->assertSame(['Archive_Billing', NULL], $this->addressRow(71));
    $this->assertTrue(FakeCivicrm::rows('Address')[70]['is_primary']);
    $this->assertTrue(FakeCivicrm::rows('Address')[70]['is_billing']);
  }

  /**
   * @legacy-covers ::afterAddressChange
   * @legacy-covers ::addressArrived
   * @legacy-covers ::addressBookProfileWithAddress
   */
  public function testCreatedIntoAddressBookProfileWithItsContent(): void {
    FakeCivicrm::table('Address', [self::crmAddress(73, 5, 'Delivery')]);
    $this->profile(10, ['address' => self::address('Anna', 'Kiss', ['locality' => 'Pécs'])]);
    $entry = $this->profile(12, ['address' => self::address('X', 'Y')]);
    $this->profile(13, ['address' => self::address()], ['uid' => 8]);
    $sync = $this->contactSync();
    $this->dispatcher->addListener(CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE, static function (ContactNamesEvent $event) use ($sync): void {
      // The loop guard holds while the profile is written.
      $sync->afterAddressChange('edit', 73);
    });

    $sync->afterAddressChange('create', 73);

    $state = $this->stateOf($entry);
    $this->assertSame(self::address(), $state['fields']['address']);
    $this->assertSame(5, $state['fields'][ContactSync::FIELD]);
    $this->assertSame(['save profile 12'], $this->log);
    $this->assertSame(['Delivery', [12]], $this->addressRow(73));
    $names = $this->eventsOf(CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE)[0];
    $this->assertSame('Dr.', $names->getContactValues()['prefix_id:label']);
    $this->assertFalse($sync->isWriting());
  }

  /**
   * @legacy-covers ::addressArrived
   * @legacy-covers ::putAddressOntoProfile
   */
  public function testCreatedIntoNewProfile(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(73, 5, 'Delivery'),
      self::crmAddress(74, 5, 'Delivery', ['country_id:name' => '']),
    ]);
    $sync = $this->contactSync();

    // An Address without a country makes no profile: an address item
    // without one is empty.
    $sync->afterAddressChange('create', 74);
    $this->assertSame([], $this->log);
    $this->assertSame(['Delivery', NULL], $this->addressRow(74));

    $sync->afterAddressChange('create', 73);
    $profile = $this->profiles[500];
    $state = $this->stateOf($profile);
    $this->assertSame(['type' => 'customer', 'uid' => 7, 'status' => TRUE], $state['created']);
    $this->assertSame(['country_code' => 'HU', 'postal_code' => '1011', 'locality' => 'Budapest', 'address_line1' => 'Fő utca 1.', 'given_name' => 'Anna', 'family_name' => 'Kiss'], $state['fields']['address']);
    $this->assertSame(['save profile 500'], $this->log);
    $this->assertSame(['Delivery', [500]], $this->addressRow(73));
    $this->assertSame(['Archive_Delivery', NULL], $this->addressRow(74));
  }

  /**
   * @legacy-covers ::beforeAddressChange
   * @legacy-covers ::afterAddressChange
   * @legacy-covers ::addressArrived
   */
  public function testUnarchived(): void {
    FakeCivicrm::table('Address', [self::crmAddress(70, 5, 'Archive_Billing', [ContactSync::ADDRESS_LINK => [11]])]);
    $profile = $this->profile(11, ['address' => self::address('Anna', 'Kiss', ['locality' => 'Pécs'])]);
    $sync = $this->contactSync();

    $sync->beforeAddressChange('edit', 70);
    FakeCivicrm::table('Address', [self::crmAddress(70, 5, 'Billing', [ContactSync::ADDRESS_LINK => [11]])]);
    $sync->afterAddressChange('edit', 70);

    $this->assertSame('Budapest', $this->stateOf($profile)['fields']['address']['locality']);
    $this->assertSame(['save profile 11'], $this->log);
  }

  /**
   * @legacy-covers ::afterAddressChange
   * @legacy-covers ::addressArrived
   */
  public function testArrivedOnContactWithoutAccount(): void {
    FakeCivicrm::table('Address', [self::crmAddress(80, 6, 'Billing'), self::crmAddress(81, 31, 'Billing')]);
    $sync = $this->contactSync();
    // Contact 6's account is gone; contact 31 has none.
    $sync->afterAddressChange('create', 80);
    $sync->afterAddressChange('create', 81);
    $this->assertSame([], $this->log);
    $this->assertSame([], FakeCivicrm::calls('Address', 'update'));
  }

  /**
   * @legacy-covers ::beforeAddressChange
   * @legacy-covers ::afterAddressChange
   * @legacy-covers ::deleteLinkedProfiles
   * @legacy-covers ::unlinkProfile
   */
  public function testArchived(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', [ContactSync::ADDRESS_LINK => [11, 12, 14]]),
      self::crmAddress(71, 6, 'Delivery', [ContactSync::ADDRESS_LINK => [12]]),
      self::crmAddress(72, 5, 'Archive_Delivery', [ContactSync::ADDRESS_LINK => [11, 13]]),
      self::crmAddress(73, 5, 'Main', [ContactSync::ADDRESS_LINK => [11]]),
    ]);
    $this->profile(11, ['address' => self::address()]);
    $this->profile(12, ['address' => self::address()]);
    $sync = $this->contactSync();

    $sync->beforeAddressChange('edit', 70);
    $rows = FakeCivicrm::rows('Address');
    $rows[70]['location_type_id:name'] = 'Archive_Billing';
    FakeCivicrm::table('Address', $rows);
    $sync->afterAddressChange('edit', 70);

    // Profile 11 deleted and unlinked everywhere; profile 12 kept, as
    // another contact's Delivery Address links it; profile 14 is gone.
    $this->assertSame(['delete profile 11'], $this->log);
    $this->assertSame(['Archive_Billing', NULL], $this->addressRow(70));
    $this->assertSame(['Delivery', [12]], $this->addressRow(71));
    $this->assertSame(['Archive_Delivery', [13]], $this->addressRow(72));
    $this->assertSame(['Main', NULL], $this->addressRow(73));
  }

  /**
   * @legacy-covers ::beforeAddressChange
   * @legacy-covers ::afterAddressChange
   * @legacy-covers ::deleteLinkedProfiles
   */
  public function testDeleted(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Delivery', [ContactSync::ADDRESS_LINK => [11]]),
      self::crmAddress(71, 5, 'Main', [ContactSync::ADDRESS_LINK => [12]]),
      self::crmAddress(72, 5, 'Billing'),
    ]);
    $this->profile(11, ['address' => self::address()]);
    $this->profile(12, ['address' => self::address()]);
    $sync = $this->contactSync();

    foreach ([70, 71, 72] as $id) {
      $sync->beforeAddressChange('delete', $id);
    }
    FakeCivicrm::table('Address', []);
    foreach ([70, 71, 72, 75] as $id) {
      $sync->afterAddressChange('delete', $id);
    }
    // Only the linked profile of the Delivery Address is deleted; nothing
    // is left to unlink.
    $this->assertSame(['delete profile 11'], $this->log);
    $this->assertSame([], FakeCivicrm::calls('Address', 'update'));
  }

  /**
   * @legacy-covers ::afterAddressChange
   * @legacy-covers ::updateLinkedProfiles
   * @legacy-covers ::putAddressOntoProfile
   */
  public function testEdited(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Archive_Billing', ['city' => 'Pécs', ContactSync::ADDRESS_LINK => [11, 12, 13, 14]]),
      self::crmAddress(71, 5, 'Delivery'),
      self::crmAddress(72, 5, 'Main', ['city' => 'Pécs', ContactSync::ADDRESS_LINK => [15]]),
    ]);
    $changed = $this->profile(11, ['address' => self::address()]);
    $this->profile(12, ['address' => self::address('Anna', 'Kiss', ['locality' => 'Pécs'])]);
    $this->profile(13, ['address' => NULL], ['has' => [ContactSync::FIELD]]);
    $this->profile(15, ['address' => self::address()]);
    $sync = $this->contactSync();

    // Edited without its earlier state kept: its own type is taken as the
    // earlier one.
    $sync->afterAddressChange('edit', 70);
    $sync->afterAddressChange('edit', 71);
    $sync->afterAddressChange('edit', 72);

    $this->assertSame('Pécs', $this->stateOf($changed)['fields']['address']['locality']);
    $this->assertSame(['save profile 11'], $this->log);
  }

  /**
   * @legacy-covers ::beforeAddressChange
   * @legacy-covers ::afterAddressChange
   */
  public function testChangesIgnored(): void {
    FakeCivicrm::table('Address', [self::crmAddress(70, 5, 'Billing', [ContactSync::ADDRESS_LINK => [11]])]);
    $this->profile(11, ['address' => self::address('Anna', 'Kiss', ['locality' => 'Pécs'])]);
    $sync = $this->contactSync();

    // Another operation; an Address gone by now; a create needs no earlier
    // state; an Address not found before its edit.
    $sync->afterAddressChange('view', 70);
    $sync->afterAddressChange('create', 79);
    $sync->beforeAddressChange('create', 70);
    $sync->beforeAddressChange('edit', 79);
    $this->assertSame(['CustomField.get', 'Address.get', 'Address.get'], FakeCivicrm::callNames());

    // CiviCRM without the link field.
    $this->addressLink(FALSE);
    $sync = $this->contactSync();
    $sync->beforeAddressChange('edit', 70);
    $sync->afterAddressChange('edit', 70);
    $this->assertSame([], $this->log);
  }

  /**
   * @legacy-covers ::beforeAddressChange
   * @legacy-covers ::afterAddressChange
   */
  public function testChangesFail(): void {
    FakeCivicrm::on('Address', 'get', new \CRM_Core_Exception('refused'));
    $sync = $this->contactSync();
    $sync->beforeAddressChange('delete', 70);
    $sync->afterAddressChange('edit', 70);
    $this->assertSame([
      'Reading CiviCRM Address 70 before its change failed: refused',
      'Writing CiviCRM Address 70 to its customer profiles failed: refused',
    ], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::createAccountProfiles
   * @legacy-covers ::contactIdOfUser
   * @legacy-covers ::addressArrived
   * @legacy-covers ::addressBookProfileWithAddress
   */
  public function testCreateAccountProfiles(): void {
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 5, 'Billing', ['is_primary' => TRUE]),
      self::crmAddress(71, 5, 'Billing', ['street_address' => 'Régi utca 2.']),
      self::crmAddress(72, 5, 'Delivery'),
      self::crmAddress(73, 5, 'Archive_Delivery'),
    ]);
    $sync = $this->contactSync();
    $sync->createAccountProfiles($this->users[7]);

    // One profile for the Billing and Delivery Address of the same content.
    $this->assertSame(['save profile 500', 'save profile 500'], $this->log);
    $this->assertSame(['Billing', [500]], $this->addressRow(70));
    $this->assertSame(['Archive_Billing', NULL], $this->addressRow(71));
    $this->assertSame(['Delivery', [500]], $this->addressRow(72));
    $this->assertSame(['Archive_Delivery', NULL], $this->addressRow(73));
    $this->assertFalse($sync->isWriting());
  }

  /**
   * @legacy-covers ::createAccountProfiles
   * @legacy-covers ::contactIdOfUser
   */
  public function testCreateAccountProfilesNothing(): void {
    FakeCivicrm::table('Address', [self::crmAddress(70, 5, 'Billing', [ContactSync::ADDRESS_LINK => [11]])]);
    $sync = $this->contactSync();
    // Linked already; an account without a contact; one not saved.
    $sync->createAccountProfiles($this->users[7]);
    $sync->createAccountProfiles($this->user(8, 'eva@example.com'));
    $sync->createAccountProfiles($this->user(0, ''));
    $this->assertSame([], $this->log);

    FakeCivicrm::on('Address', 'get', new \CRM_Core_Exception('refused'));
    $sync->createAccountProfiles($this->users[7]);
    $this->assertSame(['Making the customer profiles of user account 7 failed: refused'], $this->logger->messages('error'));
  }

}
