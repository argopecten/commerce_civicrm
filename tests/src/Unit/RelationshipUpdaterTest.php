<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\RelationshipUpdater;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests which relationships the relate service writes and end-dates.
 */
#[CoversClass(RelationshipUpdater::class)]
#[Group('commerce_civicrm')]
class RelationshipUpdaterTest extends TestCase {

  /**
   * @legacy-covers ::plan
   */
  #[DataProvider('planProvider')]
  public function testPlan(array $active, array $relate, array $end, array $expected): void {
    $this->assertSame($expected, RelationshipUpdater::plan($active, $relate, $end));
  }

  public static function planProvider(): array {
    return [
      'a new pair: written once, although named twice' => [
        [],
        [[7, 1, 2], [7, 1, 2]],
        [],
        ['create' => [[7, 1, 2]], 'end' => []],
      ],
      'a pair with an active relationship of the type: nothing written' => [
        [self::relationship(10, 7, 1, 2)],
        [[7, 1, 2]],
        [],
        ['create' => [], 'end' => []],
      ],
      'the same pair by another type: written' => [
        [self::relationship(10, 7, 1, 2)],
        [[8, 1, 2]],
        [],
        ['create' => [[8, 1, 2]], 'end' => []],
      ],
      'a pair whose relationship was end-dated has no active one: written anew' => [
        [],
        [[7, 1, 3]],
        [],
        ['create' => [[7, 1, 3]], 'end' => []],
      ],
      'end-dated by key: only the relationship of that type between those contacts' => [
        [
          self::relationship(10, 7, 1, 2),
          self::relationship(11, 7, 1, 3),
          self::relationship(12, 8, 1, 2),
          self::relationship(13, 7, 4, 2),
        ],
        [],
        [[7, 1, 2]],
        ['create' => [], 'end' => [10]],
      ],
      'a key with no active relationship: nothing end-dated' => [
        [self::relationship(10, 7, 1, 3)],
        [],
        [[7, 1, 2]],
        ['create' => [], 'end' => []],
      ],
      'the previous recipient end-dated, the new one written' => [
        [self::relationship(10, 7, 1, 2)],
        [[7, 1, 3]],
        [[7, 1, 2]],
        ['create' => [[7, 1, 3]], 'end' => [10]],
      ],
      'a key both related and end-dated in one run keeps its relationship' => [
        [self::relationship(10, 7, 1, 2)],
        [[7, 1, 2]],
        [[7, 1, 2]],
        ['create' => [], 'end' => []],
      ],
    ];
  }

  /**
   * An active relationship as CiviCRM returns it.
   */
  protected static function relationship(int $id, int $type_id, int $contact_a, int $contact_b): array {
    return [
      'id' => $id,
      'relationship_type_id' => $type_id,
      'contact_id_a' => $contact_a,
      'contact_id_b' => $contact_b,
    ];
  }

}
