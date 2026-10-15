<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ContactSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests which CiviCRM contact a new WS user account is linked to.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
class ContactSyncAccountTest extends TestCase {

  /**
   * No contact holding the e-mail.
   */
  const NONE = ['live' => [], 'primary_billing' => [], 'live_with_account' => [], 'archived' => []];

  /**
   * @legacy-covers ::emailHolders
   */
  #[DataProvider('emailHoldersProvider')]
  public function testEmailHolders(array $records, array $expected): void {
    $this->assertSame(array_merge(self::NONE, $expected), ContactSync::emailHolders($records));
  }

  public static function emailHoldersProvider(): array {
    return [
      'a live record under Billing, primary, on a contact without an account' => [
        [self::record(1, 'Billing', TRUE)],
        ['live' => [1], 'primary_billing' => [1]],
      ],
      'a record under another location type is live, not primary Billing' => [
        [self::record(1, 'Home', TRUE), self::record(2, 'Billing')],
        ['live' => [1, 2]],
      ],
      'Delivery and Archive_Delivery records find no one' => [
        [self::record(1, 'Delivery', TRUE), self::record(2, 'Archive_Delivery')],
        [],
      ],
      'Individuals only, trashed contacts skipped' => [
        [
          self::record(1, 'Billing', TRUE, FALSE, 'Organization'),
          self::record(2, 'Billing', TRUE, FALSE, 'Individual', TRUE),
        ],
        [],
      ],
      'contacts with an account told apart from those without one' => [
        [self::record(1, 'Home', FALSE, TRUE), self::record(2, 'Billing', TRUE)],
        ['live' => [2], 'primary_billing' => [2], 'live_with_account' => [1]],
      ],
      'held only archived; a contact holding it also live counts as live' => [
        [
          self::record(1, 'Archive_Billing'),
          self::record(2, 'Archive'),
          self::record(2, 'Main'),
          self::record(3, 'Archive_Billing', FALSE, TRUE),
        ],
        ['live' => [2], 'archived' => [1]],
      ],
    ];
  }

  /**
   * @legacy-covers ::accountContactChoice
   */
  #[DataProvider('accountContactChoiceProvider')]
  public function testAccountContactChoice(array $holders, ?int $expected): void {
    $this->assertSame($expected, ContactSync::accountContactChoice($holders + self::NONE));
  }

  public static function accountContactChoiceProvider(): array {
    return [
      'one contact holding it live' => [['live' => [7]], 7],
      'of several, the one holding it as its primary record under Billing' => [
        ['live' => [7, 8], 'primary_billing' => [8]],
        8,
      ],
      'of several, none holding it as primary Billing: a new contact' => [['live' => [7, 8]], NULL],
      'of several, more than one holding it as primary Billing: a new contact' => [
        ['live' => [7, 8], 'primary_billing' => [7, 8]],
        NULL,
      ],
      'none live, one holding it archived' => [['archived' => [9]], 9],
      'none live, several holding it archived: a new contact' => [['archived' => [9, 10]], NULL],
      'only contacts with an account: a new contact' => [['live_with_account' => [5]], NULL],
      'no contact: a new contact' => [[], NULL],
    ];
  }

  /**
   * @legacy-covers ::accountAddressChoice
   */
  public function testAccountAddressChoice(): void {
    $this->assertNull(ContactSync::accountAddressChoice([]));
    $this->assertSame(3, ContactSync::accountAddressChoice([['id' => 3, 'is_primary' => FALSE]])['id']);
    $this->assertSame(2, ContactSync::accountAddressChoice([
      ['id' => 5, 'is_primary' => FALSE],
      ['id' => 2, 'is_primary' => TRUE],
    ])['id'], 'The primary Address.');
    $this->assertSame(5, ContactSync::accountAddressChoice([
      ['id' => 2, 'is_primary' => FALSE],
      ['id' => 5, 'is_primary' => FALSE],
    ])['id'], 'Else the newest.');
  }

  /**
   * An e-mail record as the lookup reads it.
   */
  protected static function record(int $contact_id, string $type, bool $primary = FALSE, bool $has_account = FALSE, string $contact_type = 'Individual', bool $deleted = FALSE): array {
    return [
      'contact_id' => $contact_id,
      'location_type_id:name' => $type,
      'is_primary' => $primary,
      'contact_id.contact_type' => $contact_type,
      'contact_id.is_deleted' => $deleted,
      'has_account' => $has_account,
    ];
  }

}
