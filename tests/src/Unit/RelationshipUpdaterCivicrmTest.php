<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\RelationshipUpdater;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the relationships the relate service writes to CiviCRM.
 */
#[CoversClass(RelationshipUpdater::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class RelationshipUpdaterCivicrmTest extends CivicrmUnitTestBase {

  /**
   * Builds the updater over CiviCRM's relationship types.
   */
  protected function buildUpdater(bool $initialized = TRUE): RelationshipUpdater {
    FakeCivicrm::on('RelationshipType', 'get', [
      ['id' => 7, 'name_a_b' => 'Gift giver of'],
      ['id' => 8, 'name_a_b' => 'Employer of'],
    ]);
    return new RelationshipUpdater($this->loggerFactory(), $this->civicrmHelper($initialized));
  }

  /**
   * @legacy-covers ::relate
   * @legacy-covers ::write
   * @legacy-covers ::typeIds
   * @legacy-covers ::withTypeIds
   * @legacy-covers ::activeRelationships
   */
  public function testRelate(): void {
    $this->buildUpdater()->relate(1, 2, 'Gift giver of');

    $this->assertSame(['RelationshipType.get', 'Relationship.get', 'Relationship.create'], FakeCivicrm::callNames());
    $this->assertSame([['name_a_b', 'IN', ['Gift giver of']]], FakeCivicrm::calls('RelationshipType', 'get')[0]->where());
    $this->assertSame([
      ['relationship_type_id', 'IN', [7]],
      ['contact_id_a', 'IN', [1]],
      ['contact_id_b', 'IN', [2]],
      ['is_active', '=', TRUE],
    ], FakeCivicrm::calls('Relationship', 'get')[0]->where());
    $this->assertSame([
      'relationship_type_id' => 7,
      'contact_id_a' => 1,
      'contact_id_b' => 2,
      'is_active' => TRUE,
    ], FakeCivicrm::calls('Relationship', 'create')[0]->values());
  }

  /**
   * @legacy-covers ::endDate
   * @legacy-covers ::write
   */
  public function testEndDate(): void {
    FakeCivicrm::on('Relationship', 'get', [
      ['id' => 30, 'relationship_type_id' => 8, 'contact_id_a' => 1, 'contact_id_b' => 2],
    ]);
    $this->buildUpdater()->endDate(1, 2, 'Employer of', '2026-10-07');

    $update = FakeCivicrm::calls('Relationship', 'update')[0];
    $this->assertSame([['id', 'IN', [30]]], $update->where());
    $this->assertSame(['end_date' => '2026-10-07', 'is_active' => FALSE], $update->values());
    $this->assertSame([], FakeCivicrm::calls('Relationship', 'create'));
  }

  /**
   * @legacy-covers ::write
   * @legacy-covers ::typeIds
   */
  public function testTypesLookedUpOnce(): void {
    $updater = $this->buildUpdater();
    $updater->relate(1, 2, 'Gift giver of');
    $updater->relate(1, 3, 'Gift giver of');
    $this->assertCount(1, FakeCivicrm::calls('RelationshipType', 'get'));
    $this->assertCount(2, FakeCivicrm::calls('Relationship', 'create'));
  }

  /**
   * @legacy-covers ::write
   * @legacy-covers ::typeIds
   * @legacy-covers ::withTypeIds
   * @legacy-covers ::activeRelationships
   */
  public function testNothingWrittenForUnknownTypeOrContacts(): void {
    $updater = $this->buildUpdater();
    $updater->write([
      ['No such type', 1, 2],
      ['Gift giver of', 0, 2],
      ['Gift giver of', 3, 3],
    ], [], '');

    // No relationship left to read, none to write.
    $this->assertSame(['RelationshipType.get'], FakeCivicrm::callNames());
    $this->assertSame(['CiviCRM has no relationship type named No such type; no relationship of it is written.'], $this->logger->messages('warning'));
  }

  /**
   * @legacy-covers ::write
   */
  public function testNothingToWriteOrNoCivicrm(): void {
    $this->buildUpdater()->write([], [], '');
    $this->buildUpdater(FALSE)->relate(1, 2, 'Gift giver of');
    $this->assertSame([], FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::write
   */
  public function testReadRefused(): void {
    $updater = new RelationshipUpdater($this->loggerFactory(), $this->civicrmHelper());
    FakeCivicrm::on('RelationshipType', 'get', new \CRM_Core_Exception('refused'));
    $updater->relate(1, 2, 'Gift giver of');
    $this->assertSame(['Reading CiviCRM relationships failed: refused'], $this->logger->messages('error'));
    $this->assertSame(['RelationshipType.get'], FakeCivicrm::callNames());
  }

  /**
   * @legacy-covers ::write
   */
  public function testWritesRefused(): void {
    FakeCivicrm::on('Relationship', 'get', [
      ['id' => 30, 'relationship_type_id' => 8, 'contact_id_a' => 1, 'contact_id_b' => 2],
    ]);
    FakeCivicrm::on('Relationship', 'update', new \CRM_Core_Exception('no update'));
    FakeCivicrm::on('Relationship', 'create', new \CRM_Core_Exception('no create'));
    $this->buildUpdater()->write([['Gift giver of', 1, 3]], [['Employer of', 1, 2]], '2026-10-07');

    $this->assertSame([
      'End-dating CiviCRM relationships 30 failed: no update',
      'Relating CiviCRM contact 1 to contact 3 by relationship type 7 failed: no create',
    ], $this->logger->messages('error'));
  }

}
