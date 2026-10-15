<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ContactSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the rule that puts the WS user account's e-mail under Billing.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
class ContactSyncEmailTest extends TestCase {

  /**
   * @legacy-covers ::sameEmail
   */
  public function testSameEmail(): void {
    $this->assertTrue(ContactSync::sameEmail('Anna.Kovacs@Example.hu ', 'anna.kovacs@example.hu'));
    $this->assertFalse(ContactSync::sameEmail('anna@example.hu', 'anna2@example.hu'));
    $this->assertFalse(ContactSync::sameEmail('', 'anna@example.hu'));
  }

  /**
   * @legacy-covers ::billingEmailPlan
   */
  #[DataProvider('billingEmailPlanProvider')]
  public function testBillingEmailPlan(array $records, string $email, ?int $target_id, array $expected): void {
    $this->assertSame($expected, ContactSync::billingEmailPlan($records, $email, $target_id));
  }

  public static function billingEmailPlanProvider(): array {
    return [
      'a new e-mail: created under Billing, takes the flags, the earlier one archived' => [
        [self::record(1, 'old@example.hu', 'Billing', TRUE, TRUE)],
        'new@example.hu',
        NULL,
        [
          'target' => NULL,
          'values' => ['email' => 'new@example.hu', 'location_type_id:name' => 'Billing', 'is_primary' => TRUE, 'is_bulkmail' => TRUE],
          'archive' => [1],
        ],
      ],
      'an archived record of the e-mail reused' => [
        [
          self::record(1, 'old@example.hu', 'Archive_Billing'),
          self::record(2, 'new@example.hu', 'Billing', TRUE),
        ],
        'old@example.hu',
        NULL,
        [
          'target' => 1,
          'values' => ['location_type_id:name' => 'Billing', 'is_primary' => TRUE],
          'archive' => [2],
        ],
      ],
      'a record under the default location type moved to Billing, its flags kept' => [
        [self::record(1, 'anna@example.hu', 'Home', TRUE)],
        'anna@example.hu',
        NULL,
        [
          'target' => 1,
          'values' => ['location_type_id:name' => 'Billing'],
          'archive' => [],
        ],
      ],
      'a reused record keeps the primary it has' => [
        [
          self::record(1, 'main@example.hu', 'Main', TRUE),
          self::record(2, 'old@example.hu', 'Billing'),
        ],
        'main@example.hu',
        NULL,
        [
          'target' => 1,
          'values' => ['location_type_id:name' => 'Billing'],
          'archive' => [2],
        ],
      ],
      'a primary under another type stays there' => [
        [
          self::record(1, 'main@example.hu', 'Main', TRUE),
          self::record(2, 'old@example.hu', 'Billing'),
        ],
        'new@example.hu',
        NULL,
        [
          'target' => NULL,
          'values' => ['email' => 'new@example.hu', 'location_type_id:name' => 'Billing'],
          'archive' => [2],
        ],
      ],
      'a record under Delivery is never reused' => [
        [
          self::record(1, 'old@example.hu', 'Billing', TRUE),
          self::record(2, 'pdf@example.hu', 'Delivery', FALSE, TRUE),
          self::record(3, 'older@example.hu', 'Archive_Delivery'),
        ],
        'pdf@example.hu',
        NULL,
        [
          'target' => NULL,
          'values' => ['email' => 'pdf@example.hu', 'location_type_id:name' => 'Billing', 'is_primary' => TRUE],
          'archive' => [1],
        ],
      ],
      'the record under Billing is preferred among records of the e-mail' => [
        [
          self::record(1, 'anna@example.hu', 'Home', TRUE),
          self::record(2, 'anna@example.hu', 'Billing'),
        ],
        'anna@example.hu',
        NULL,
        [
          'target' => 2,
          'values' => [],
          'archive' => [],
        ],
      ],
      'a change of letter case only changes nothing' => [
        [self::record(1, 'anna@example.hu', 'Billing', TRUE)],
        'Anna@Example.HU',
        NULL,
        [
          'target' => 1,
          'values' => [],
          'archive' => [],
        ],
      ],
      'a known record: the earlier Billing record archived, its flags passed on' => [
        [
          self::record(1, 'old@example.hu', 'Billing', TRUE),
          self::record(2, 'new@example.hu', 'Billing'),
        ],
        'new@example.hu',
        2,
        [
          'target' => 2,
          'values' => ['is_primary' => TRUE],
          'archive' => [1],
        ],
      ],
    ];
  }

  /**
   * An e-mail record as the synchronisation reads it.
   */
  protected static function record(int $id, string $email, string $type, bool $primary = FALSE, bool $bulkmail = FALSE): array {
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
