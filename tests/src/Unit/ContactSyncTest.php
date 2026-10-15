<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ContactSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the pure parts of the contact synchronisation.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
class ContactSyncTest extends TestCase {

  /**
   * @legacy-covers ::contactNamesFromAddress
   */
  public function testContactNamesFromAddress(): void {
    $this->assertSame(
      ['first_name' => 'János', 'last_name' => 'Kovács'],
      ContactSync::contactNamesFromAddress([
        'given_name' => ' János ',
        'family_name' => 'Kovács',
        'locality' => 'Budapest',
      ])
    );
    $this->assertSame(
      ['first_name' => '', 'last_name' => ''],
      ContactSync::contactNamesFromAddress([])
    );
  }

  /**
   * @legacy-covers ::sameName
   */
  #[DataProvider('sameNameProvider')]
  public function testSameName(array $delivery, array $billing, bool $expected): void {
    $this->assertSame($expected, ContactSync::sameName($delivery, $billing));
  }

  public static function sameNameProvider(): array {
    $billing = ['given_name' => 'János', 'family_name' => 'Kovács'];
    return [
      'same first and last name' => [
        ['given_name' => 'János', 'family_name' => 'Kovács', 'address_line1' => 'Fő utca 1.'],
        $billing,
        TRUE,
      ],
      'surrounding spaces do not count' => [
        ['given_name' => 'János ', 'family_name' => ' Kovács'],
        $billing,
        TRUE,
      ],
      'another person' => [
        ['given_name' => 'Éva', 'family_name' => 'Kovács'],
        $billing,
        FALSE,
      ],
      'a delivery without a name is nobody' => [
        [],
        [],
        FALSE,
      ],
    ];
  }

  /**
   * @legacy-covers ::matchRecipient
   */
  #[DataProvider('matchRecipientProvider')]
  public function testMatchRecipient(array $delivery, array $recipients, ?int $expected): void {
    $this->assertSame($expected, ContactSync::matchRecipient($delivery, 7, $recipients));
  }

  public static function matchRecipientProvider(): array {
    $delivery = ['given_name' => 'Anna', 'family_name' => 'Kiss', 'locality' => 'Szeged'];
    $recipient = static fn (int $buyer, int $contact_id, array $address): array => [
      'buyer' => $buyer,
      'contact_id' => $contact_id,
      'address' => $address,
    ];
    return [
      'same first and last name found, whatever the address' => [
        $delivery,
        [$recipient(7, 41, ['given_name' => 'Anna', 'family_name' => 'Kiss', 'locality' => 'Pécs'])],
        41,
      ],
      'the first match wins' => [
        $delivery,
        [
          $recipient(7, 41, ['given_name' => 'Anna', 'family_name' => 'Kiss']),
          $recipient(7, 42, ['given_name' => 'Anna', 'family_name' => 'Kiss']),
        ],
        41,
      ],
      'another first name is another person' => [
        $delivery,
        [$recipient(7, 41, ['given_name' => 'Éva', 'family_name' => 'Kiss'])],
        NULL,
      ],
      'another buyer\'s recipient never' => [
        $delivery,
        [$recipient(8, 52, ['given_name' => 'Anna', 'family_name' => 'Kiss'])],
        NULL,
      ],
      'no recipients' => [
        $delivery,
        [],
        NULL,
      ],
      'a delivery without a name matches nobody' => [
        [],
        [$recipient(7, 41, [])],
        NULL,
      ],
    ];
  }

  /**
   * @legacy-covers ::namesOntoAddress
   */
  public function testNamesOntoAddress(): void {
    $address = ['given_name' => 'János', 'family_name' => 'Kovács', 'locality' => 'Budapest'];

    $this->assertSame(
      ['given_name' => 'János', 'family_name' => 'Nagy', 'locality' => 'Budapest'],
      ContactSync::namesOntoAddress($address, ['first_name' => 'János', 'last_name' => 'Nagy'])
    );
    // A name the contact lacks leaves the address's name alone.
    $this->assertSame(
      $address,
      ContactSync::namesOntoAddress($address, ['first_name' => NULL, 'last_name' => ''])
    );
  }

}
