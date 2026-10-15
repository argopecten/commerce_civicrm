<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ContactSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the rules that write the live delivery phone and delivery e-mail.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
class ContactSyncDeliveryTest extends TestCase {

  /**
   * @legacy-covers ::phoneDigits
   * @legacy-covers ::samePhone
   */
  public function testSamePhone(): void {
    $this->assertSame('36301234567', ContactSync::phoneDigits('+36 (30) 123-4567'));
    $this->assertTrue(ContactSync::samePhone('+36 30 123 4567', '36/30-1234567'));
    $this->assertFalse(ContactSync::samePhone('+36 30 123 4567', '06 30 123 4567'));
    $this->assertFalse(ContactSync::samePhone('', ''));
    $this->assertFalse(ContactSync::samePhone('-', '/'));
  }

  /**
   * @legacy-covers ::deliveryPhonePlan
   */
  #[DataProvider('deliveryPhonePlanProvider')]
  public function testDeliveryPhonePlan(array $records, string $phone, array $expected): void {
    $this->assertSame($expected, ContactSync::deliveryPhonePlan($records, $phone));
  }

  public static function deliveryPhonePlanProvider(): array {
    return [
      'the first delivery phone: created under Delivery, no phone type' => [
        [],
        ' +36 30 123 4567 ',
        [
          'target' => NULL,
          'values' => ['phone' => '+36 30 123 4567', 'location_type_id:name' => 'Delivery'],
          'archive' => [],
        ],
      ],
      'another number: created, the previous one archived, the primary flag passed on' => [
        [self::phone(1, '+36 30 111 1111', 'Delivery', TRUE)],
        '+36 30 222 2222',
        [
          'target' => NULL,
          'values' => ['phone' => '+36 30 222 2222', 'location_type_id:name' => 'Delivery', 'is_primary' => TRUE],
          'archive' => [1],
        ],
      ],
      'an archived record of the number moved back, the live one archived' => [
        [
          self::phone(1, '+36 30 111 1111', 'Archive_Delivery'),
          self::phone(2, '+36 30 222 2222', 'Delivery'),
        ],
        '+36 30 111 1111',
        [
          'target' => 1,
          'values' => ['location_type_id:name' => 'Delivery'],
          'archive' => [2],
        ],
      ],
      'the number written differently is the same number' => [
        [self::phone(1, '+36 (30) 111-1111', 'Archive_Delivery')],
        '36 30 1111111',
        [
          'target' => 1,
          'values' => ['location_type_id:name' => 'Delivery'],
          'archive' => [],
        ],
      ],
      'the live phone again: nothing written' => [
        [self::phone(1, '+36 30 111 1111', 'Delivery', TRUE)],
        '+36 30 111 1111',
        [
          'target' => 1,
          'values' => [],
          'archive' => [],
        ],
      ],
      'a record of the number under another location type takes no part' => [
        [self::phone(1, '+36 30 111 1111', 'Home', TRUE)],
        '+36 30 111 1111',
        [
          'target' => NULL,
          'values' => ['phone' => '+36 30 111 1111', 'location_type_id:name' => 'Delivery'],
          'archive' => [],
        ],
      ],
      'every other phone under Delivery archived, the primary among them passed on' => [
        [
          self::phone(1, '+36 30 111 1111', 'Delivery'),
          self::phone(2, '+36 30 222 2222', 'Delivery', TRUE),
          self::phone(3, '+36 30 333 3333', 'Archive_Delivery'),
        ],
        '+36 30 333 3333',
        [
          'target' => 3,
          'values' => ['location_type_id:name' => 'Delivery', 'is_primary' => TRUE],
          'archive' => [1, 2],
        ],
      ],
      'the live record preferred to an archived one of the same number' => [
        [
          self::phone(1, '+36 30 111 1111', 'Archive_Delivery'),
          self::phone(2, '+36 30 111 1111', 'Delivery'),
        ],
        '+36 30 111 1111',
        [
          'target' => 2,
          'values' => [],
          'archive' => [],
        ],
      ],
    ];
  }

  /**
   * @legacy-covers ::deliveryEmailPlan
   */
  #[DataProvider('deliveryEmailPlanProvider')]
  public function testDeliveryEmailPlan(array $records, string $email, array $expected): void {
    $this->assertSame($expected, ContactSync::deliveryEmailPlan($records, $email));
  }

  public static function deliveryEmailPlanProvider(): array {
    return [
      'the first delivery e-mail: created under Delivery with the bulk-mail flag' => [
        [],
        'PDF@Example.hu',
        [
          'target' => NULL,
          'values' => ['email' => 'pdf@example.hu', 'location_type_id:name' => 'Delivery', 'is_bulkmail' => TRUE],
          'archive' => [],
        ],
      ],
      'another e-mail: created, the previous one archived' => [
        [self::email(1, 'old@example.hu', 'Delivery', FALSE, TRUE)],
        'new@example.hu',
        [
          'target' => NULL,
          'values' => ['email' => 'new@example.hu', 'location_type_id:name' => 'Delivery', 'is_bulkmail' => TRUE],
          'archive' => [1],
        ],
      ],
      'an archived record of the e-mail moved back with the bulk-mail flag' => [
        [
          self::email(1, 'old@example.hu', 'Archive_Delivery'),
          self::email(2, 'new@example.hu', 'Delivery', FALSE, TRUE),
        ],
        'Old@Example.hu',
        [
          'target' => 1,
          'values' => ['location_type_id:name' => 'Delivery', 'is_bulkmail' => TRUE],
          'archive' => [2],
        ],
      ],
      'the live e-mail again: nothing written' => [
        [self::email(1, 'pdf@example.hu', 'Delivery', FALSE, TRUE)],
        'pdf@example.hu',
        [
          'target' => 1,
          'values' => [],
          'archive' => [],
        ],
      ],
      'the live e-mail without the bulk-mail flag takes it' => [
        [self::email(1, 'pdf@example.hu', 'Delivery')],
        'pdf@example.hu',
        [
          'target' => 1,
          'values' => ['is_bulkmail' => TRUE],
          'archive' => [],
        ],
      ],
      'the account e-mail under Billing is not reused: a Delivery record beside it' => [
        [self::email(1, 'anna@example.hu', 'Billing', TRUE)],
        'anna@example.hu',
        [
          'target' => NULL,
          'values' => ['email' => 'anna@example.hu', 'location_type_id:name' => 'Delivery', 'is_bulkmail' => TRUE],
          'archive' => [],
        ],
      ],
      'the primary flag of the archived one passed on' => [
        [self::email(1, 'old@example.hu', 'Delivery', TRUE, TRUE)],
        'new@example.hu',
        [
          'target' => NULL,
          'values' => ['email' => 'new@example.hu', 'location_type_id:name' => 'Delivery', 'is_primary' => TRUE, 'is_bulkmail' => TRUE],
          'archive' => [1],
        ],
      ],
    ];
  }

  /**
   * A phone record as the synchronisation reads it.
   */
  protected static function phone(int $id, string $phone, string $type, bool $primary = FALSE): array {
    return [
      'id' => $id,
      'phone' => $phone,
      'location_type_id:name' => $type,
      'is_primary' => $primary,
    ];
  }

  /**
   * An e-mail record as the synchronisation reads it.
   */
  protected static function email(int $id, string $email, string $type, bool $primary = FALSE, bool $bulkmail = FALSE): array {
    return [
      'id' => $id,
      'contact_id' => 7,
      'email' => $email,
      'location_type_id:name' => $type,
      'is_primary' => $primary,
      'is_bulkmail' => $bulkmail,
    ];
  }

}
