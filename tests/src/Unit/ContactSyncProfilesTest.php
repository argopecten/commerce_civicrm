<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\ContactNamesEvent;
use Drupal\commerce_civicrm\Event\OrganizationProfileEvent;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeAction;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a CiviCRM contact's edits reaching the profiles, merges and trashes.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ContactSyncProfilesTest extends ContactSyncTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual', 'first_name' => 'Anna', 'last_name' => 'Szabó', 'prefix_id:label' => 'Dr.'],
      ['id' => 20, 'contact_type' => 'Organization', 'organization_name' => 'Minta Kft.', 'Company.tax_number' => '12345676-1-42'],
    ]);
    FakeCivicrm::table('UFMatch', [
      ['id' => 1, 'uf_id' => 7, 'contact_id' => 5, 'uf_name' => 'anna@example.com'],
      ['id' => 2, 'uf_id' => 8, 'contact_id' => 6, 'uf_name' => 'eva@example.com'],
    ]);
    FakeCivicrm::table('Address', [
      self::crmAddress(70, 20, 'Billing', [ContactSync::ADDRESS_LINK => [11, 12]]),
      self::crmAddress(71, 20, 'Archive_Billing', [ContactSync::ADDRESS_LINK => [12, 13]]),
      self::crmAddress(72, 20, 'Main', [ContactSync::ADDRESS_LINK => [14]]),
    ]);
    $this->addressLink();
  }

  /**
   * @legacy-covers ::pushOrganizationToProfiles
   * @legacy-covers ::addressLinkReady
   * @legacy-covers ::asWriter
   */
  public function testPushOrganizationToProfiles(): void {
    foreach ([11, 12, 13, 14] as $id) {
      $this->profile($id, ['address' => self::address()]);
    }
    $sync = $this->contactSync();
    $this->dispatcher->addListener(CommerceCivicrmEvents::ORGANIZATION_TO_PROFILE, static function (OrganizationProfileEvent $event) use ($sync): void {
      // The loop guard holds while the profiles are written.
      $sync->pushOrganizationToProfiles(20);
      if ($event->getProfile()->id() !== 12) {
        $event->markProfileChanged();
      }
    });

    $sync->pushOrganizationToProfiles(20);

    $events = $this->eventsOf(CommerceCivicrmEvents::ORGANIZATION_TO_PROFILE);
    $this->assertSame([11, 12, 13], array_map(static fn (OrganizationProfileEvent $event) => $event->getProfile()->id(), $events));
    $this->assertSame(['organization_name' => 'Minta Kft.', 'Company.tax_number' => '12345676-1-42'], $events[0]->getContactValues());
    $this->assertSame(20, $events[0]->getContactId());
    $this->assertSame(['save profile 11', 'save profile 13'], $this->log);
    $this->assertFalse($sync->isWriting());
    // The link field is looked up once.
    $this->assertCount(1, FakeCivicrm::calls('CustomField', 'get'));
  }

  /**
   * @legacy-covers ::pushOrganizationToProfiles
   * @legacy-covers ::afterCustomValues
   */
  public function testPushOrganizationToProfilesNothing(): void {
    $this->profile(11, ['address' => self::address()]);
    $sync = $this->contactSync();
    // An Individual; a contact that is gone; an Organization without linked
    // profiles.
    $sync->pushOrganizationToProfiles(5);
    $sync->pushOrganizationToProfiles(99);
    FakeCivicrm::table('Address', []);
    $sync->pushOrganizationToProfiles(20);
    $this->assertSame([], $this->events);

    // Profiles without the field, or CiviCRM without the link field.
    $this->enabled = FALSE;
    $this->contactSync()->pushOrganizationToProfiles(20);
    $this->enabled = TRUE;
    $this->addressLink(FALSE);
    $this->contactSync()->pushOrganizationToProfiles(20);
    $this->assertSame(['CustomField.get', 'Contact.get', 'Contact.get', 'Contact.get', 'Address.get', 'CustomField.get'], FakeCivicrm::callNames());
  }

  /**
   * @legacy-covers ::pushOrganizationToProfiles
   * @legacy-covers ::addressLinkReady
   */
  public function testPushOrganizationToProfilesFails(): void {
    FakeCivicrm::on('Contact', 'get', new \CRM_Core_Exception('refused'));
    $this->contactSync()->pushOrganizationToProfiles(20);
    $this->assertSame(['Writing CiviCRM Organization contact 20 to its address-book profiles failed: refused'], $this->logger->messages('error'));

    // The link field's lookup refused, or CiviCRM not started: not ready.
    FakeCivicrm::on('CustomField', 'get', new \CRM_Core_Exception('no custom fields'));
    $this->assertFalse($this->contactSync()->addressLinkReady());
    $this->assertSame('Looking up the CiviCRM Address link field failed: no custom fields', $this->logger->messages('error')[1]);
    $this->initialized = FALSE;
    $this->assertFalse($this->contactSync()->addressLinkReady());
  }

  /**
   * @legacy-covers ::afterCustomValues
   */
  public function testAfterCustomValues(): void {
    $this->profile(11, ['address' => self::address()]);
    FakeCivicrm::on('CustomGroup', 'get', static fn (FakeAction $call): array => match ($call->whereValue('id')) {
      1 => [['extends' => 'Organization']],
      2 => [['extends' => 'Contact']],
      3 => [['extends' => 'Address']],
      4 => [],
    });
    $sync = $this->contactSync();

    $sync->afterCustomValues(1, 20);
    $sync->afterCustomValues(1, 20);
    $sync->afterCustomValues(2, 20);
    $sync->afterCustomValues(3, 70);
    $sync->afterCustomValues(4, 20);
    // Each group looked up once; the contact groups pushed.
    $this->assertCount(4, FakeCivicrm::calls('CustomGroup', 'get'));
    $this->assertCount(3, $this->eventsOf(CommerceCivicrmEvents::ORGANIZATION_TO_PROFILE));
  }

  /**
   * @legacy-covers ::afterCustomValues
   */
  public function testAfterCustomValuesNothing(): void {
    FakeCivicrm::on('CustomGroup', 'get', new \CRM_Core_Exception('refused'));
    $this->contactSync()->afterCustomValues(1, 20);
    $this->assertSame(['Looking up CiviCRM custom group 1 failed: refused'], $this->logger->messages('error'));

    $this->initialized = FALSE;
    $this->contactSync()->afterCustomValues(1, 20);
    $this->assertCount(1, FakeCivicrm::calls('CustomGroup', 'get'));

    // While the service writes, the hook returns at once.
    $this->initialized = TRUE;
    $sync = $this->contactSync();
    $this->profile(11, ['address' => self::address()]);
    $this->dispatcher->addListener(CommerceCivicrmEvents::ORGANIZATION_TO_PROFILE, static function () use ($sync): void {
      $sync->afterCustomValues(1, 20);
    });
    FakeCivicrm::on('CustomGroup', 'get', [['extends' => 'Organization']]);
    $sync->afterCustomValues(1, 20);
    $this->assertCount(2, FakeCivicrm::calls('CustomGroup', 'get'));
  }

  /**
   * @legacy-covers ::pushContactToProfiles
   * @legacy-covers ::profileIdsRecording
   */
  public function testPushContactToProfiles(): void {
    $renamed = $this->profile(1, ['address' => self::address('Anna', 'Kiss'), ContactSync::FIELD => 5]);
    $unchanged = $this->profile(2, ['address' => self::address('Anna', 'Szabó'), ContactSync::FIELD => 5]);
    $prefixed = $this->profile(3, ['address' => self::address('Anna', 'Szabó'), ContactSync::FIELD => 5]);
    $without_address = $this->profile(4, ['address' => NULL, ContactSync::FIELD => 5]);
    $this->profile(5, ['address' => self::address('Éva', 'Nagy'), ContactSync::FIELD => 30]);
    $this->profile(6, ['address' => self::address(), ContactSync::FIELD => 5], ['bundle' => 'shipping']);
    $sync = $this->contactSync();
    $this->dispatcher->addListener(CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE, static function (ContactNamesEvent $event) use ($sync): void {
      $sync->pushContactToProfiles(5);
      if ($event->getProfile()->id() === 3) {
        $event->markProfileChanged();
      }
    });

    $sync->pushContactToProfiles(5);

    $this->assertSame('Szabó', $this->stateOf($renamed)['fields']['address']['family_name']);
    $this->assertSame(['save profile 1', 'save profile 3'], $this->log);
    $events = $this->eventsOf(CommerceCivicrmEvents::CONTACT_NAMES_TO_PROFILE);
    $this->assertSame([1, 2, 3, 4], array_map(static fn (ContactNamesEvent $event) => $event->getProfile()->id(), $events));
    $this->assertSame('Dr.', $events[0]->getContactValues()['prefix_id:label']);
    $this->assertFalse($sync->isWriting());
    $this->assertSame(1, count(FakeCivicrm::calls('Contact', 'get')));
    $this->assertNull($this->stateOf($without_address)['fields']['address']);
    $this->assertSame('Szabó', $this->stateOf($unchanged)['fields']['address']['family_name']);
    $this->assertSame('Szabó', $this->stateOf($prefixed)['fields']['address']['family_name']);
  }

  /**
   * @legacy-covers ::pushContactToProfiles
   */
  public function testPushContactToProfilesNothing(): void {
    $sync = $this->contactSync();
    // No profile records the contact.
    $sync->pushContactToProfiles(5);
    // The contact is gone.
    $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 99]);
    $sync->pushContactToProfiles(99);
    // CiviCRM not started; profiles without the field.
    $this->initialized = FALSE;
    $this->contactSync()->pushContactToProfiles(99);
    $this->enabled = FALSE;
    $this->contactSync()->pushContactToProfiles(99);
    $this->assertSame(['Contact.get'], FakeCivicrm::callNames());
    $this->assertSame([], $this->events);
  }

  /**
   * @legacy-covers ::pushContactToProfiles
   */
  public function testPushContactToProfilesFails(): void {
    $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    FakeCivicrm::on('Contact', 'get', new \CRM_Core_Exception('refused'));
    $sync = $this->contactSync();
    $sync->pushContactToProfiles(5);
    $this->assertSame(['Writing CiviCRM contact 5 to its customer profiles failed: refused'], $this->logger->messages('error'));
    $this->assertFalse($sync->isWriting());
  }

  /**
   * @legacy-covers ::onMerge
   * @legacy-covers ::userIdsOf
   */
  public function testOnMerge(): void {
    $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 6]);
    $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 5]);
    $sqls = ['UPDATE civicrm_email SET contact_id = 30 WHERE contact_id = 6'];

    // The merged-away contact 6 has an account, the survivor 30 none.
    $this->contactSync()->onMerge($sqls, 30, 6, ['civicrm_email']);
    $this->assertSame(30, $this->stateOf($this->profiles[1])['fields'][ContactSync::FIELD]);
    $this->assertSame(5, $this->stateOf($this->profiles[2])['fields'][ContactSync::FIELD]);
    $this->assertSame(['save profile 1'], $this->log);
    $this->assertSame('UPDATE civicrm_uf_match SET contact_id = 30 WHERE contact_id = 6', $sqls[1]);

    // The merge moves the Users table itself; profiles without the field.
    $sqls = [];
    $this->enabled = FALSE;
    $this->contactSync()->onMerge($sqls, 30, 6, ['civicrm_uf_match']);
    // The merged-away contact without an account.
    $this->contactSync()->onMerge($sqls, 6, 30, []);
    $this->assertSame([], $sqls);
    $this->assertSame([], FakeCivicrm::$rollbacks);
  }

  /**
   * @legacy-covers ::onMerge
   */
  public function testOnMergeRefused(): void {
    $sqls = [];
    try {
      $this->contactSync()->onMerge($sqls, 5, 6, []);
      $this->fail('A merge of two contacts with accounts is refused.');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertSame('Both contacts have a webshop user account (7, 8): one CiviCRM contact per webshop user account, so they are not merged.', $e->getMessage());
    }
    $this->assertSame([FALSE], FakeCivicrm::$rollbacks);
    $this->assertSame([], $sqls);
  }

  /**
   * @legacy-covers ::trashRefusal
   * @legacy-covers ::userIdsOf
   */
  public function testTrashRefusal(): void {
    $this->profile(1, ['address' => self::address(), ContactSync::FIELD => 5]);
    $this->profile(2, ['address' => self::address(), ContactSync::FIELD => 30]);
    $sync = $this->contactSync();

    $this->assertSame('This contact cannot be trashed while the webshop records it: webshop user account 7; webshop customer profile 1.', $sync->trashRefusal(5));
    $this->assertSame('This contact cannot be trashed while the webshop records it: webshop customer profile 2.', $sync->trashRefusal(30));
    $this->assertSame('This contact cannot be trashed while the webshop records it: webshop user account 8.', $sync->trashRefusal(6));
    $this->assertNull($sync->trashRefusal(20));

    // Profiles without the field and CiviCRM not started: nothing records it.
    $this->enabled = FALSE;
    $this->initialized = FALSE;
    $this->assertNull($this->contactSync()->trashRefusal(5));
  }

}
