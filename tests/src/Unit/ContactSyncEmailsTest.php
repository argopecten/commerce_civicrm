<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the WS user account's e-mail and the CiviCRM e-mail under Billing.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ContactSyncEmailsTest extends ContactSyncTestBase {

  /**
   * The id of the Billing location type.
   */
  const BILLING = 5;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    FakeCivicrm::table('Contact', [
      ['id' => 5, 'contact_type' => 'Individual'],
      ['id' => 6, 'contact_type' => 'Individual'],
    ]);
    FakeCivicrm::table('UFMatch', [
      ['id' => 1, 'uf_id' => 7, 'contact_id' => 5, 'uf_name' => 'old@example.com'],
      ['id' => 2, 'uf_id' => 8, 'contact_id' => 6, 'uf_name' => 'eva@example.com'],
    ]);
    FakeCivicrm::table('Email', []);
    FakeCivicrm::table('LocationType', [
      ['id' => 1, 'name' => 'Home'],
      ['id' => self::BILLING, 'name' => 'Billing'],
      ['id' => 6, 'name' => 'Archive_Billing'],
      ['id' => 7, 'name' => 'Delivery'],
    ]);
  }

  /**
   * An Email row.
   */
  protected static function email(int $id, int $contact_id, string $email, string $type, bool $primary = FALSE, bool $bulkmail = FALSE, array $values = []): array {
    return $values + [
      'id' => $id,
      'contact_id' => $contact_id,
      'email' => $email,
      'location_type_id:name' => $type,
      'is_primary' => $primary,
      'is_bulkmail' => $bulkmail,
      'contact_id.contact_type' => 'Individual',
      'contact_id.is_deleted' => FALSE,
    ];
  }

  /**
   * The e-mail records as [email, type, primary, bulk mail], by id.
   */
  protected function emails(): array {
    return array_map(static fn (array $row): array => [$row['email'], $row['location_type_id:name'], $row['is_primary'] ?? NULL, $row['is_bulkmail'] ?? NULL], FakeCivicrm::rows('Email'));
  }

  /**
   * @legacy-covers ::writeAccountEmail
   * @legacy-covers ::contactIdOfUser
   * @legacy-covers ::emailRecords
   * @legacy-covers ::emailQuery
   * @legacy-covers ::applyBillingEmailPlan
   * @legacy-covers ::writeUfName
   */
  public function testWriteAccountEmail(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'previous@example.com', 'Billing', TRUE, TRUE),
      self::email(2, 5, 'anna@example.com', 'Home'),
      self::email(3, 5, 'anna@example.com', 'Delivery'),
    ]);
    $sync = $this->contactSync();
    $sync->writeAccountEmail($this->user(7, ' Anna@Example.com '));

    $this->assertSame([
      1 => ['previous@example.com', 'Archive_Billing', FALSE, FALSE],
      2 => ['anna@example.com', 'Billing', TRUE, TRUE],
      3 => ['anna@example.com', 'Delivery', FALSE, FALSE],
    ], $this->emails());
    $this->assertSame('anna@example.com', FakeCivicrm::rows('UFMatch')[1]['uf_name']);
    $this->assertFalse($sync->isWriting());
  }

  /**
   * @legacy-covers ::writeAccountEmail
   * @legacy-covers ::applyBillingEmailPlan
   * @legacy-covers ::writeUfName
   */
  public function testWriteAccountEmailNewOrInPlace(): void {
    $sync = $this->contactSync();
    // No record of the e-mail: one is made.
    $sync->writeAccountEmail($this->user(7, 'anna@example.com'));
    $this->assertSame([1 => ['anna@example.com', 'Billing', NULL, NULL]], $this->emails());
    $this->assertSame(5, FakeCivicrm::rows('Email')[1]['contact_id']);

    // There already: nothing written; uf_name already the e-mail.
    FakeCivicrm::$actions = [];
    $sync->writeAccountEmail($this->user(7, 'anna@example.com'));
    $this->assertSame(['UFMatch.get', 'Email.get', 'UFMatch.get'], FakeCivicrm::callNames());
  }

  /**
   * @legacy-covers ::writeAccountEmail
   */
  public function testWriteAccountEmailNothing(): void {
    $sync = $this->contactSync();
    // No e-mail; not saved; no contact.
    $sync->writeAccountEmail($this->user(7, ' '));
    $sync->writeAccountEmail($this->user(0, 'anna@example.com'));
    $sync->writeAccountEmail($this->user(9, 'ida@example.com'));
    $this->assertSame(['UFMatch.get'], FakeCivicrm::callNames());

    $this->initialized = FALSE;
    $this->contactSync()->writeAccountEmail($this->user(7, 'anna@example.com'));
    $this->assertCount(1, FakeCivicrm::$actions);

    $this->initialized = TRUE;
    FakeCivicrm::on('Email', 'get', new \CRM_Core_Exception('refused'));
    $this->contactSync()->writeAccountEmail($this->user(7, 'anna@example.com'));
    $this->assertSame(['Writing the e-mail of user account 7 to CiviCRM failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::onAccountUpdate
   */
  public function testOnAccountUpdate(): void {
    $sync = $this->contactSync();
    // No original; the e-mail unchanged, letter case aside.
    $sync->onAccountUpdate($this->user(7, 'new@example.com'));
    $sync->onAccountUpdate($this->user(7, 'New@Example.com', 'new@example.com'));
    $this->assertSame([], FakeCivicrm::$actions);

    $sync->onAccountUpdate($this->user(7, 'new@example.com', 'old@example.com'));
    $this->assertSame([1 => ['new@example.com', 'Billing', NULL, NULL]], $this->emails());
  }

  /**
   * @legacy-covers ::knownEmailHolders
   */
  public function testKnownEmailHolders(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing', TRUE),
      self::email(2, 30, 'anna@example.com', 'Billing', TRUE),
      self::email(3, 31, 'anna@example.com', 'Archive_Billing'),
      self::email(4, 32, 'other@example.com', 'Billing'),
    ]);
    $sync = $this->contactSync();
    $this->assertSame([
      'live' => [30],
      'primary_billing' => [30],
      'live_with_account' => [5],
      'archived' => [31],
    ], $sync->knownEmailHolders(' Anna@Example.com '));
    $this->assertSame([['contact_id', 'IN', [5, 30, 31]]], FakeCivicrm::calls('UFMatch', 'get')[0]->where());

    // Nobody holds it: no account lookup.
    $none = ['live' => [], 'primary_billing' => [], 'live_with_account' => [], 'archived' => []];
    $this->assertSame($none, $sync->knownEmailHolders('nobody@example.com'));
    $this->assertSame($none, $sync->knownEmailHolders(' '));
    $this->assertCount(1, FakeCivicrm::calls('UFMatch', 'get'));

    $this->initialized = FALSE;
    $this->assertSame($none, $this->contactSync()->knownEmailHolders('anna@example.com'));
    $this->initialized = TRUE;
    FakeCivicrm::on('Email', 'get', new \CRM_Core_Exception('refused'));
    $this->assertSame($none, $this->contactSync()->knownEmailHolders('anna@example.com'));
    $this->assertSame(['Looking up the CiviCRM contacts holding anna@example.com failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::linkAccount
   */
  public function testLinkAccountToContact(): void {
    FakeCivicrm::table('Email', [self::email(1, 30, 'ida@example.com', 'Home')]);
    $sync = $this->contactSync();
    $sync->linkAccount($this->user(9, 'Ida@Example.com'));

    $this->assertSame(['uf_id' => 9, 'uf_name' => 'ida@example.com', 'contact_id' => 30, 'domain_id' => 1, 'id' => 3], FakeCivicrm::rows('UFMatch')[3]);
    $this->assertCount(2, FakeCivicrm::rows('Contact'));
    $this->assertFalse($sync->isWriting());
  }

  /**
   * @legacy-covers ::linkAccount
   */
  public function testLinkAccountToNewContact(): void {
    $this->contactSync()->linkAccount($this->user(9, 'ida@example.com'));

    $this->assertSame(['contact_type' => 'Individual', 'display_name' => 'ida@example.com', 'sort_name' => 'ida@example.com', 'id' => 7], FakeCivicrm::rows('Contact')[7]);
    $this->assertSame([1 => ['ida@example.com', 'Billing', TRUE, NULL]], $this->emails());
    $this->assertSame(7, FakeCivicrm::rows('Email')[1]['contact_id']);
    $this->assertSame(7, FakeCivicrm::rows('UFMatch')[3]['contact_id']);
  }

  /**
   * @legacy-covers ::linkAccount
   */
  public function testLinkAccountNothing(): void {
    $sync = $this->contactSync();
    // Linked already; no e-mail; not saved.
    $sync->linkAccount($this->user(7, 'anna@example.com'));
    $sync->linkAccount($this->user(9, ''));
    $sync->linkAccount($this->user(0, 'ida@example.com'));
    $this->assertSame(['UFMatch.get'], FakeCivicrm::callNames());

    $this->initialized = FALSE;
    $this->contactSync()->linkAccount($this->user(9, 'ida@example.com'));
    $this->assertCount(1, FakeCivicrm::$actions);

    $this->initialized = TRUE;
    FakeCivicrm::on('UFMatch', 'create', new \CRM_Core_Exception('refused'));
    $this->contactSync()->linkAccount($this->user(9, 'ida@example.com'));
    $this->assertSame(['Linking user account 9 to its CiviCRM contact failed: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::emailLiveOnOtherContact
   * @legacy-covers ::liveEmailCount
   */
  public function testEmailLiveOnOtherContact(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing'),
      self::email(2, 30, 'archived@example.com', 'Archive_Delivery'),
      self::email(3, 31, 'trashed@example.com', 'Home', FALSE, FALSE, ['contact_id.is_deleted' => TRUE]),
      self::email(4, 32, 'eva@example.com', 'Home'),
    ]);
    $sync = $this->contactSync();
    $this->assertFalse($sync->emailLiveOnOtherContact('anna@example.com', 7));
    $this->assertFalse($sync->emailLiveOnOtherContact('archived@example.com', 7));
    $this->assertFalse($sync->emailLiveOnOtherContact('trashed@example.com', 7));
    $this->assertTrue($sync->emailLiveOnOtherContact('Eva@Example.com', 7));
    // An account without a contact: every contact is another.
    $this->assertTrue($sync->emailLiveOnOtherContact('anna@example.com', 9));

    $this->initialized = FALSE;
    $this->assertFalse($this->contactSync()->emailLiveOnOtherContact('eva@example.com', 7));
  }

  /**
   * @legacy-covers ::validateEmailForm
   * @legacy-covers ::locationTypeNames
   * @legacy-covers ::billingEmailRefusal
   * @legacy-covers ::emailUsedByOtherAccount
   * @legacy-covers ::onlyBillingEmailRefusal
   * @legacy-covers ::userIdsOf
   */
  public function testValidateEmailForm(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing'),
      self::email(2, 30, 'taken@example.com', 'Home'),
    ]);
    $this->user(7, 'anna@example.com');
    $this->user(8, 'account@example.com');
    $sync = $this->contactSync();

    $this->assertSame([], $sync->validateEmailForm(5, [
      1 => ['email' => 'Anna@Example.com', 'location_type_id' => self::BILLING],
      2 => ['email' => 'home@example.com', 'location_type_id' => 1],
      3 => ['email' => '', 'location_type_id' => self::BILLING],
    ]));
    $this->assertSame([
      'email[1][email]' => 'account@example.com is the e-mail of another webshop user account, so it cannot be the Billing e-mail of this contact.',
      'email[2][email]' => 'taken@example.com is a live e-mail of another contact, so it cannot be the Billing e-mail of this contact.',
    ], $sync->validateEmailForm(5, [
      1 => ['email' => 'account@example.com', 'location_type_id' => self::BILLING],
      2 => ['email' => 'taken@example.com', 'location_type_id' => (string) self::BILLING],
      3 => ['email' => 'free@example.com', 'location_type_id' => self::BILLING],
    ]));
    $only = 'This contact has a webshop user account, whose e-mail is its Billing e-mail: add a new Billing e-mail before moving or deleting this one.';
    $this->assertSame(['email[4][location_type_id]' => $only], $sync->validateEmailForm(5, [4 => ['email' => 'anna@example.com', 'location_type_id' => 1]]));
    $this->assertSame(['email[1][location_type_id]' => $only], $sync->validateEmailForm(5, []));
    // Location types looked up once.
    $this->assertCount(1, FakeCivicrm::calls('LocationType', 'get'));

    // A contact without an account; CiviCRM not started.
    $this->assertSame([], $sync->validateEmailForm(30, [1 => ['email' => 'account@example.com', 'location_type_id' => self::BILLING]]));
    $this->initialized = FALSE;
    $this->assertSame([], $this->contactSync()->validateEmailForm(5, []));
  }

  /**
   * @legacy-covers ::beforeEmailChange
   * @legacy-covers ::emailRecord
   * @legacy-covers ::otherBillingEmailCount
   */
  public function testBeforeEmailChangeRefusals(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing'),
      self::email(2, 5, 'home@example.com', 'Home'),
      self::email(3, 30, 'taken@example.com', 'Home'),
      self::email(4, 6, 'eva@example.com', 'Billing'),
      self::email(5, 6, 'eva2@example.com', 'Billing'),
    ]);
    $sync = $this->contactSync();
    $refused = function (string $op, ?int $id, array $params) use ($sync): ?string {
      try {
        $sync->beforeEmailChange($op, $id, $params);
        return NULL;
      }
      catch (\CRM_Core_Exception $e) {
        return $e->getMessage();
      }
    };
    $taken = 'taken@example.com is a live e-mail of another contact, so it cannot be the Billing e-mail of this contact.';
    $only = 'This contact has a webshop user account, whose e-mail is its Billing e-mail: add a new Billing e-mail before moving or deleting this one.';

    // Under Billing an e-mail another contact holds live: refused, when
    // created, moved there or edited there.
    $this->assertSame($taken, $refused('create', NULL, ['contact_id' => 5, 'email' => 'taken@example.com', 'location_type_id' => self::BILLING]));
    $this->assertSame($taken, $refused('edit', 2, ['email' => 'taken@example.com', 'location_type_id' => self::BILLING]));
    $this->assertSame($taken, $refused('edit', 1, ['email' => 'taken@example.com']));
    // The only Billing record moved away or deleted: refused; one of two: not.
    $this->assertSame($only, $refused('edit', 1, ['location_type_id' => 1]));
    $this->assertSame($only, $refused('delete', 1, []));
    $this->assertNull($refused('delete', 4, []));
    // Free e-mails, other location types, the same e-mail: written.
    $this->assertNull($refused('create', NULL, ['contact_id' => 5, 'email' => 'free@example.com', 'location_type_id' => self::BILLING]));
    $this->assertNull($refused('edit', 2, ['email' => 'taken@example.com']));
    $this->assertNull($refused('edit', 1, ['email' => 'ANNA@example.com', 'location_type_id' => self::BILLING]));
    // A location type CiviCRM does not know is not Billing.
    $this->assertSame($only, $refused('edit', 1, ['location_type_id' => 99]));
  }

  /**
   * @legacy-covers ::beforeEmailChange
   */
  public function testBeforeEmailChangeNotChecked(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing'),
      self::email(3, 30, 'taken@example.com', 'Home'),
    ]);
    $sync = $this->contactSync();
    // Other operations; contacts without an account; no contact.
    $sync->beforeEmailChange('view', 1, []);
    $sync->beforeEmailChange('edit', 3, ['email' => 'x@example.com', 'location_type_id' => self::BILLING]);
    $sync->beforeEmailChange('create', NULL, ['email' => 'taken@example.com']);
    // A contact a CiviCRM form checked: left to the form.
    $sync->validateEmailForm(5, [1 => ['email' => 'anna@example.com', 'location_type_id' => self::BILLING]]);
    $sync->beforeEmailChange('delete', 1, []);

    $this->initialized = FALSE;
    $this->contactSync()->beforeEmailChange('delete', 1, []);
    // Nothing counted the contact's other Billing e-mails: no refusal checked.
    $this->assertSame(['Email.get', 'UFMatch.get', 'UFMatch.get', 'LocationType.get', 'Email.get', 'Email.get', 'UFMatch.get'], FakeCivicrm::callNames());
  }

  /**
   * Notes the change of an e-mail record, as CiviCRM's hooks report it.
   *
   * @param array $after
   *   The record after the change; empty for a deleted one.
   */
  protected function change($sync, string $op, int $id, array $params, array $after): void {
    $sync->beforeEmailChange($op, $op === 'create' ? NULL : $id, $params);
    $rows = FakeCivicrm::rows('Email');
    if ($after) {
      $rows[$id] = $after;
    }
    else {
      unset($rows[$id]);
    }
    FakeCivicrm::table('Email', $rows);
    $sync->afterEmailChange($op, $id);
  }

  /**
   * @legacy-covers ::afterEmailChange
   * @legacy-covers ::afterEmailCommit
   * @legacy-covers ::writeBillingEmailToAccounts
   */
  public function testBillingEmailEditedInCivicrm(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing', TRUE),
      self::email(2, 5, 'home@example.com', 'Home'),
    ]);
    $user = $this->user(7, 'Anna@Example.com');
    $sync = $this->contactSync();

    // Edited twice before the commit: the first e-mail is kept.
    $this->change($sync, 'edit', 1, ['email' => 'anna.k@example.com'], self::email(1, 5, 'anna.k@example.com', 'Billing', TRUE));
    $this->change($sync, 'edit', 1, ['email' => 'anna.kiss@example.com'], self::email(1, 5, 'anna.kiss@example.com', 'Billing', TRUE));
    $sync->afterEmailCommit();

    $this->assertSame([
      1 => ['anna.kiss@example.com', 'Billing', TRUE, FALSE],
      2 => ['home@example.com', 'Home', FALSE, FALSE],
      3 => ['anna@example.com', 'Archive_Billing', FALSE, FALSE],
    ], $this->emails());
    $this->assertSame('anna.kiss@example.com', $user->getEmail());
    $this->assertSame(['save user 7'], $this->log);
    $this->assertSame('anna.kiss@example.com', FakeCivicrm::rows('UFMatch')[1]['uf_name']);
    $this->assertFalse($sync->isWriting());

    // Nothing noted any more.
    FakeCivicrm::$actions = [];
    $sync->afterEmailCommit();
    $this->assertSame([], FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::afterEmailChange
   * @legacy-covers ::afterEmailCommit
   * @legacy-covers ::writeBillingEmailToAccounts
   */
  public function testBillingEmailMovedInCivicrm(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing', TRUE, TRUE),
      self::email(2, 5, 'home@example.com', 'Home'),
      self::email(4, 6, 'eva@example.com', 'Billing'),
    ]);
    $this->user(7, 'anna@example.com');
    // A user id CiviCRM links, without its WS user account.
    $this->users[8] = new \stdClass();
    $sync = $this->contactSync();

    // Moved under Billing, then a record created there.
    $this->change($sync, 'edit', 2, ['location_type_id' => self::BILLING], self::email(2, 5, 'home@example.com', 'Billing'));
    $this->change($sync, 'create', 9, ['contact_id' => 6, 'email' => 'eva.n@example.com', 'location_type_id' => self::BILLING], self::email(9, 6, 'eva.n@example.com', 'Billing'));
    $sync->afterEmailCommit();

    $this->assertSame([
      1 => ['anna@example.com', 'Archive_Billing', FALSE, FALSE],
      2 => ['home@example.com', 'Billing', TRUE, TRUE],
      4 => ['eva@example.com', 'Archive_Billing', FALSE, FALSE],
      9 => ['eva.n@example.com', 'Billing', FALSE, FALSE],
    ], $this->emails());
    $this->assertSame('home@example.com', $this->users[7]->getEmail());
    $this->assertSame('home@example.com', FakeCivicrm::rows('UFMatch')[1]['uf_name']);
    // No WS user account to write to.
    $this->assertSame('eva@example.com', FakeCivicrm::rows('UFMatch')[2]['uf_name']);
  }

  /**
   * @legacy-covers ::afterEmailChange
   * @legacy-covers ::afterEmailCommit
   * @legacy-covers ::writeBillingEmailToAccounts
   */
  public function testEmailChangesWithoutEffect(): void {
    FakeCivicrm::table('Email', [
      self::email(1, 5, 'anna@example.com', 'Billing', TRUE),
      self::email(2, 5, 'home@example.com', 'Home'),
      self::email(3, 30, 'ida@example.com', 'Billing'),
    ]);
    $this->user(7, 'anna@example.com');
    $sync = $this->contactSync();

    // Another location type; a contact without an account; an edit of
    // nothing but letter case; an edit not seen before; a deleted record.
    $this->change($sync, 'edit', 2, ['email' => 'home2@example.com'], self::email(2, 5, 'home2@example.com', 'Home'));
    $this->change($sync, 'edit', 3, ['email' => 'ida2@example.com'], self::email(3, 30, 'ida2@example.com', 'Billing'));
    $this->change($sync, 'edit', 1, ['email' => 'Anna@Example.com'], self::email(1, 5, 'anna@example.com', 'Billing', TRUE));
    $sync->afterEmailChange('edit', 1);
    $sync->afterEmailChange('delete', 1);
    $sync->afterEmailCommit();
    $this->assertSame([], $this->log);
    $this->assertSame([], FakeCivicrm::calls('Email', 'create'));

    // A record noted, then moved away from Billing before the commit, and a
    // contact without a Billing record by then.
    $this->change($sync, 'create', 8, ['contact_id' => 5, 'email' => 'new@example.com', 'location_type_id' => self::BILLING], self::email(8, 5, 'new@example.com', 'Billing'));
    FakeCivicrm::table('Email', [self::email(8, 5, 'new@example.com', 'Home')]);
    $sync->afterEmailCommit();
    $this->assertSame([], $this->log);

    // CiviCRM not started.
    $this->change($sync, 'create', 9, ['contact_id' => 5, 'email' => 'new2@example.com', 'location_type_id' => self::BILLING], self::email(9, 5, 'new2@example.com', 'Billing'));
    $this->initialized = FALSE;
    FakeCivicrm::$actions = [];
    $sync->afterEmailChange('create', 9);
    $sync->afterEmailCommit();
    $this->assertSame([], FakeCivicrm::$actions);
    $this->assertSame([], $this->log);
  }

  /**
   * @legacy-covers ::afterEmailChange
   * @legacy-covers ::afterEmailCommit
   */
  public function testEmailChangesFail(): void {
    FakeCivicrm::table('Email', [self::email(1, 5, 'anna@example.com', 'Billing', TRUE)]);
    $this->user(7, 'anna@example.com');
    $sync = $this->contactSync();
    $this->change($sync, 'edit', 1, ['email' => 'anna.k@example.com'], self::email(1, 5, 'anna.k@example.com', 'Billing', TRUE));

    FakeCivicrm::on('Email', 'get', new \CRM_Core_Exception('refused'));
    $sync->afterEmailChange('create', 2);
    $sync->afterEmailCommit();
    $this->assertSame([
      'Reading CiviCRM e-mail 2 after its change failed: refused',
      'Writing the Billing e-mail of CiviCRM contact 5 to its user account failed: refused',
    ], $this->logger->messages('error'));
  }

}
