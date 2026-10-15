<?php

namespace Drupal\commerce_civicrm\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;

/**
 * Relates CiviCRM contacts by a relationship type name, and end-dates them.
 *
 * A relationship is keyed by its type — named by name_a_b — and its contacts
 * A and B. A pair has at most one active relationship of a type: relating a
 * pair that has one writes nothing, relating a pair whose relationship was
 * end-dated writes a new one. End-dating writes the end date the caller
 * passes and switches the relationship off (is_active) in the same write: an
 * end date alone leaves a relationship active until CiviCRM's scheduled job
 * for expired relationships runs after that day, and CiviCRM's own duplicate
 * check counts it until then. Nothing is deleted.
 */
class RelationshipUpdater {

  /**
   * The logger service.
   */
  protected LoggerChannelInterface $logger;

  /**
   * CiviCRM relationship type ids by name_a_b; FALSE for a name it lacks.
   */
  protected array $typeIds = [];

  /**
   * Constructs a RelationshipUpdater object.
   */
  public function __construct(
    LoggerChannelFactoryInterface $logger_factory,
    protected readonly CivicrmHelper $civicrmHelper,
  ) {
    $this->logger = $logger_factory->get('commerce_civicrm');
  }

  /**
   * Relates contact A to contact B by a relationship type name.
   *
   * @param int $contact_a
   *   The CiviCRM contact that is contact A.
   * @param int $contact_b
   *   The CiviCRM contact that is contact B.
   * @param string $type
   *   The relationship type's name_a_b.
   */
  public function relate(int $contact_a, int $contact_b, string $type): void {
    $this->write([[$type, $contact_a, $contact_b]], [], '');
  }

  /**
   * End-dates the active relationship of a type between contact A and B.
   *
   * @param int $contact_a
   *   The CiviCRM contact that is contact A.
   * @param int $contact_b
   *   The CiviCRM contact that is contact B.
   * @param string $type
   *   The relationship type's name_a_b.
   * @param string $end_date
   *   The end date, Y-m-d.
   */
  public function endDate(int $contact_a, int $contact_b, string $type, string $end_date): void {
    $this->write([], [[$type, $contact_a, $contact_b]], $end_date);
  }

  /**
   * Relates pairs and end-dates others in one run.
   *
   * @param array $relate
   *   The relationships to write, each [type name_a_b, contact A, contact B].
   * @param array $end
   *   The relationships to end-date, each [type name_a_b, contact A,
   *   contact B].
   * @param string $end_date
   *   The end date of those, Y-m-d.
   */
  public function write(array $relate, array $end, string $end_date): void {
    if ((!$relate && !$end) || !$this->civicrmHelper->initialize()) {
      return;
    }
    try {
      $type_ids = $this->typeIds(array_column(array_merge($relate, $end), 0));
      $relate = self::withTypeIds($relate, $type_ids);
      $end = self::withTypeIds($end, $type_ids);
      $plan = self::plan($this->activeRelationships(array_merge($relate, $end)), $relate, $end);
    }
    catch (\Exception $e) {
      $this->logger->error('Reading CiviCRM relationships failed: @error', ['@error' => $e->getMessage()]);
      return;
    }

    if ($plan['end']) {
      try {
        \Civi\Api4\Relationship::update(FALSE)
          ->addWhere('id', 'IN', $plan['end'])
          ->addValue('end_date', $end_date)
          ->addValue('is_active', FALSE)
          ->execute();
      }
      catch (\Exception $e) {
        $this->logger->error('End-dating CiviCRM relationships @ids failed: @error', [
          '@ids' => implode(', ', $plan['end']),
          '@error' => $e->getMessage(),
        ]);
      }
    }
    foreach ($plan['create'] as [$type_id, $contact_a, $contact_b]) {
      try {
        \Civi\Api4\Relationship::create(FALSE)
          ->addValue('relationship_type_id', $type_id)
          ->addValue('contact_id_a', $contact_a)
          ->addValue('contact_id_b', $contact_b)
          ->addValue('is_active', TRUE)
          ->execute();
      }
      catch (\Exception $e) {
        $this->logger->error('Relating CiviCRM contact @a to contact @b by relationship type @type failed: @error', [
          '@a' => $contact_a,
          '@b' => $contact_b,
          '@type' => $type_id,
          '@error' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * The relationships to create and the ones to end-date.
   *
   * @param array $active
   *   The active relationships of the types and contacts involved, each with
   *   'id', 'relationship_type_id', 'contact_id_a' and 'contact_id_b'.
   * @param array $relate
   *   The relationships to write, each [type id, contact A, contact B].
   * @param array $end
   *   The relationships to end-date, each [type id, contact A, contact B].
   *
   * @return array
   *   'create': the relationships to create, each [type id, contact A,
   *   contact B] — once per key, none for a key with an active relationship.
   *   'end': the ids of the active relationships whose key is end-dated. A key
   *   both related and end-dated in the same run keeps its relationship.
   */
  public static function plan(array $active, array $relate, array $end): array {
    $active_ids = [];
    foreach ($active as $row) {
      $key = self::key((int) $row['relationship_type_id'], (int) $row['contact_id_a'], (int) $row['contact_id_b']);
      $active_ids[$key][] = (int) $row['id'];
    }

    $related = [];
    $create = [];
    foreach ($relate as [$type_id, $contact_a, $contact_b]) {
      $key = self::key($type_id, $contact_a, $contact_b);
      if (isset($related[$key])) {
        continue;
      }
      $related[$key] = TRUE;
      if (!isset($active_ids[$key])) {
        $create[] = [$type_id, $contact_a, $contact_b];
      }
    }

    $end_ids = [];
    foreach ($end as [$type_id, $contact_a, $contact_b]) {
      $key = self::key($type_id, $contact_a, $contact_b);
      if (!isset($related[$key])) {
        foreach ($active_ids[$key] ?? [] as $id) {
          $end_ids[$id] = $id;
        }
      }
    }

    return ['create' => $create, 'end' => array_values($end_ids)];
  }

  /**
   * The key of a relationship: its type and its contacts A and B.
   */
  protected static function key(int $type_id, int $contact_a, int $contact_b): string {
    return $type_id . ':' . $contact_a . ':' . $contact_b;
  }

  /**
   * Relationships with their type named by id.
   *
   * A type CiviCRM lacks, a missing contact and a contact related to itself
   * drop out.
   *
   * @param array $relationships
   *   Each [type name_a_b, contact A, contact B].
   * @param array $type_ids
   *   The type ids by name_a_b, FALSE for a name CiviCRM lacks.
   *
   * @return array
   *   Each [type id, contact A, contact B].
   */
  protected static function withTypeIds(array $relationships, array $type_ids): array {
    $named = [];
    foreach ($relationships as [$type, $contact_a, $contact_b]) {
      $contact_a = (int) $contact_a;
      $contact_b = (int) $contact_b;
      if (!empty($type_ids[$type]) && $contact_a && $contact_b && $contact_a !== $contact_b) {
        $named[] = [$type_ids[$type], $contact_a, $contact_b];
      }
    }
    return $named;
  }

  /**
   * The CiviCRM relationship type ids by name_a_b.
   *
   * @param string[] $names
   *   The name_a_b values to look up.
   *
   * @return array
   *   The type ids by name_a_b, FALSE for a name CiviCRM lacks.
   */
  protected function typeIds(array $names): array {
    $missing = array_values(array_diff(array_unique($names), array_keys($this->typeIds)));
    if ($missing) {
      $found = \Civi\Api4\RelationshipType::get(FALSE)
        ->addSelect('id', 'name_a_b')
        ->addWhere('name_a_b', 'IN', $missing)
        ->execute()
        ->column('id', 'name_a_b');
      foreach ($missing as $name) {
        $this->typeIds[$name] = isset($found[$name]) ? (int) $found[$name] : FALSE;
        if (!isset($found[$name])) {
          $this->logger->warning('CiviCRM has no relationship type named @name; no relationship of it is written.', ['@name' => $name]);
        }
      }
    }
    return $this->typeIds;
  }

  /**
   * The active relationships among the types and contacts involved.
   *
   * @param array $relationships
   *   Each [type id, contact A, contact B].
   *
   * @return array
   *   Each with 'id', 'relationship_type_id', 'contact_id_a', 'contact_id_b'.
   */
  protected function activeRelationships(array $relationships): array {
    if (!$relationships) {
      return [];
    }
    return \Civi\Api4\Relationship::get(FALSE)
      ->addSelect('id', 'relationship_type_id', 'contact_id_a', 'contact_id_b')
      ->addWhere('relationship_type_id', 'IN', array_values(array_unique(array_column($relationships, 0))))
      ->addWhere('contact_id_a', 'IN', array_values(array_unique(array_column($relationships, 1))))
      ->addWhere('contact_id_b', 'IN', array_values(array_unique(array_column($relationships, 2))))
      ->addWhere('is_active', '=', TRUE)
      ->execute()
      ->getArrayCopy();
  }

}
