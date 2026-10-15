<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ContactSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the pure parts of the address synchronisation.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
class ContactSyncAddressTest extends TestCase {

  /**
   * @legacy-covers ::crmAddressFromProfileAddress
   */
  public function testCrmAddressFromProfileAddress(): void {
    $this->assertSame(
      [
        'country_id:name' => 'HU',
        'postal_code' => '1061',
        'city' => 'Budapest',
        'street_address' => 'Andrássy út 12. 3/4',
      ],
      ContactSync::crmAddressFromProfileAddress([
        'country_code' => 'hu',
        'postal_code' => ' 1061',
        'locality' => 'Budapest ',
        'address_line1' => 'Andrássy út 12. 3/4',
        'given_name' => 'János',
      ])
    );
    $this->assertSame(
      ['country_id:name' => '', 'postal_code' => '', 'city' => '', 'street_address' => ''],
      ContactSync::crmAddressFromProfileAddress([])
    );
  }

  /**
   * @legacy-covers ::crmAddressOntoProfileAddress
   */
  public function testCrmAddressOntoProfileAddress(): void {
    $profile_address = [
      'country_code' => 'HU',
      'postal_code' => '1061',
      'locality' => 'Budapest',
      'address_line1' => 'Andrássy út 12.',
      'given_name' => 'János',
      'family_name' => 'Kovács',
      'organization' => '',
    ];
    $this->assertSame(
      [
        'country_code' => 'AT',
        'postal_code' => '1010',
        'locality' => 'Wien',
        'address_line1' => 'Kärntner Straße 5',
        'given_name' => 'János',
        'family_name' => 'Kovács',
        'organization' => '',
      ],
      ContactSync::crmAddressOntoProfileAddress($profile_address, [
        'country_id:name' => 'at',
        'postal_code' => '1010',
        'city' => 'Wien',
        'street_address' => 'Kärntner Straße 5',
      ])
    );

    // An Address without a country leaves the profile's.
    $this->assertSame('HU', ContactSync::crmAddressOntoProfileAddress($profile_address, [
      'country_id:name' => NULL,
      'postal_code' => '6720',
      'city' => 'Szeged',
      'street_address' => 'Kárász utca 1.',
    ])['country_code']);

    // A profile without an address takes the Address as it is.
    $this->assertSame(
      [
        'country_code' => 'HU',
        'postal_code' => '6720',
        'locality' => 'Szeged',
        'address_line1' => 'Kárász utca 1.',
      ],
      ContactSync::crmAddressOntoProfileAddress([], [
        'country_id:name' => 'HU',
        'postal_code' => '6720',
        'city' => 'Szeged',
        'street_address' => 'Kárász utca 1.',
      ])
    );
  }

  /**
   * @legacy-covers ::sameAddress
   */
  #[DataProvider('sameAddressProvider')]
  public function testSameAddress(array $other, bool $expected): void {
    $address = [
      'country_id:name' => 'HU',
      'postal_code' => '1061',
      'city' => 'Budapest',
      'street_address' => 'Andrássy út 12.',
      'id' => 5,
    ];
    $this->assertSame($expected, ContactSync::sameAddress($address, $other));
  }

  public static function sameAddressProvider(): array {
    $same = [
      'country_id:name' => 'HU',
      'postal_code' => '1061',
      'city' => 'Budapest',
      'street_address' => 'Andrássy út 12.',
    ];
    return [
      'the same address' => [$same, TRUE],
      'letter case and spaces aside' => [['city' => ' BUDAPEST', 'street_address' => 'andrássy  út 12.'] + $same, TRUE],
      'another postal code' => [['postal_code' => '1062'] + $same, FALSE],
      'another street line' => [['street_address' => 'Andrássy út 14.'] + $same, FALSE],
      'another country' => [['country_id:name' => 'AT'] + $same, FALSE],
      'a country missing on one side' => [['country_id:name' => NULL] + $same, FALSE],
    ];
  }

  /**
   * @legacy-covers ::isEmptyAddress
   */
  public function testIsEmptyAddress(): void {
    $this->assertTrue(ContactSync::isEmptyAddress(['country_id:name' => 'HU', 'postal_code' => ' ', 'city' => '', 'street_address' => NULL]));
    $this->assertFalse(ContactSync::isEmptyAddress(['country_id:name' => 'HU', 'city' => 'Budapest']));
  }

  /**
   * @legacy-covers ::linkedIds
   */
  #[DataProvider('linkedIdsProvider')]
  public function testLinkedIds(mixed $value, array $expected): void {
    $this->assertSame($expected, ContactSync::linkedIds($value));
  }

  public static function linkedIdsProvider(): array {
    return [
      'several ids' => [[12, '15', 12], [12, 15]],
      'one id' => ['7', [7]],
      'none' => [NULL, []],
      'an empty field' => ['', []],
      'an empty list' => [[], []],
      'zero is no id' => [[0, 3], [3]],
    ];
  }

  /**
   * @legacy-covers ::addressBookEntryChoice
   */
  #[DataProvider('addressBookEntryChoiceProvider')]
  public function testAddressBookEntryChoice(array $linked_ids, array $owners, ?int $expected): void {
    $this->assertSame($expected, ContactSync::addressBookEntryChoice($linked_ids, $owners, 7));
  }

  public static function addressBookEntryChoiceProvider(): array {
    return [
      'the one the user account owns' => [[11, 12], [11 => 5, 12 => 7], 12],
      'the first of several it owns' => [[13, 12], [12 => 7, 13 => 7], 13],
      'no id' => [[], [], NULL],
      'none owned by it' => [[11], [11 => 5], NULL],
      'a linked profile that no longer exists' => [[14], [], NULL],
    ];
  }

  /**
   * @legacy-covers ::sameContentChoice
   */
  #[DataProvider('sameContentChoiceProvider')]
  public function testSameContentChoice(array $addresses, ?int $expected): void {
    $values = [
      'country_id:name' => 'HU',
      'postal_code' => '1061',
      'city' => 'Budapest',
      'street_address' => 'Andrássy út 12.',
    ];
    $this->assertSame($expected, ContactSync::sameContentChoice($addresses, $values, 'Delivery'));
  }

  public static function sameContentChoiceProvider(): array {
    $same = [
      'country_id:name' => 'HU',
      'postal_code' => '1061',
      'city' => 'Budapest',
      'street_address' => 'Andrássy út 12.',
    ];
    $live = ['location_type_id:name' => 'Delivery'] + $same;
    $archived = ['location_type_id:name' => 'Archive_Delivery'] + $same;
    $other = ['location_type_id:name' => 'Delivery', 'street_address' => 'Andrássy út 14.'] + $same;
    return [
      'the live one' => [[['id' => 3] + $archived, ['id' => 2] + $live], 2],
      'an archived one, the newest' => [[['id' => 4] + $archived, ['id' => 9] + $archived, ['id' => 5] + $other], 9],
      'none with the content' => [[['id' => 5] + $other], NULL],
      'no Address' => [[], NULL],
    ];
  }

}
