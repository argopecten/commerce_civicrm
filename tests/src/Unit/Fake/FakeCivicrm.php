<?php

namespace Drupal\Tests\commerce_civicrm\Unit\Fake;

use Civi\Api4\Generic\Result;

/**
 * A programmable stand-in for CiviCRM's API, for unit tests.
 *
 * install() declares the API4 entity classes the module calls
 * (\Civi\Api4\Contact, ...) and the few CiviCRM and Drupal globals it reaches
 * (stubs.php) as fakes, so the module's code runs without a booted CiviCRM.
 * A test programs the result of each entity and action with on(), or gives an
 * entity an in-memory table with table(), whose get, create, update and
 * delete then work on its rows; it reads the calls made from $actions. A
 * result programmed with on() goes before the table. A class declared cannot
 * be undeclared: a test
 * using the fake runs in a process of its own
 * (#[RunTestsInSeparateProcesses]), so no other test meets the fakes and no
 * test meets the real CiviCRM classes here.
 */
final class FakeCivicrm {

  /**
   * The API4 calls executed, in order.
   *
   * @var \Drupal\Tests\commerce_civicrm\Unit\Fake\FakeAction[]
   */
  public static array $actions = [];

  /**
   * The programmed results, by "Entity.action".
   */
  private static array $responses = [];

  /**
   * The in-memory tables: rows by entity.
   */
  private static array $tables = [];

  /**
   * CiviCRM's settings, as \Civi::settings() gives them; a Throwable to throw.
   */
  public static array|\Throwable $settings = [];

  /**
   * The values passed to \CRM_Core_Transaction::rollbackIfFalse().
   */
  public static array $rollbacks = [];

  /**
   * The calls of the Drupal functions stubs.php declares: [function, args].
   */
  public static array $functionCalls = [];

  /**
   * Declares the fakes and clears what an earlier test programmed.
   *
   * @throws \LogicException
   *   When the real CiviCRM classes are loaded in this process.
   */
  public static function install(): void {
    if (!class_exists('Civi\Api4\Contact', FALSE)) {
      require_once __DIR__ . '/stubs.php';
    }
    if (!is_subclass_of('Civi\Api4\Contact', FakeEntity::class)) {
      throw new \LogicException('The real CiviCRM API is loaded in this process: run the test in a separate process.');
    }
    self::$actions = [];
    self::$responses = [];
    self::$tables = [];
    self::$settings = [];
    self::$rollbacks = [];
    self::$functionCalls = [];
  }

  /**
   * Programs what an entity's action returns.
   *
   * @param string $entity
   *   The API4 entity, e.g. 'Contact'.
   * @param string $action
   *   The action, e.g. 'get'.
   * @param array|\Civi\Api4\Generic\Result|\Throwable|\Closure $response
   *   The rows; a Result; a Throwable to throw; or a closure taking the
   *   FakeAction and returning any of these.
   */
  public static function on(string $entity, string $action, array|Result|\Throwable|\Closure $response): void {
    self::$responses[$entity . '.' . $action] = $response;
  }

  /**
   * Gives an entity an in-memory table.
   *
   * @param string $entity
   *   The API4 entity, e.g. 'Address'.
   * @param array $rows
   *   The rows, each with its 'id' and the fields the code reads, under the
   *   API4 names it uses ('location_type_id:name', 'Commerce_Profile.profile_id',
   *   'contact_id.is_deleted', ...).
   */
  public static function table(string $entity, array $rows): void {
    self::$tables[$entity] = array_values($rows);
  }

  /**
   * The rows of an in-memory table, by id.
   */
  public static function rows(string $entity): array {
    return array_column(self::$tables[$entity] ?? [], NULL, 'id');
  }

  /**
   * Executes a call: records it and returns what was programmed for it.
   *
   * An entity and action nothing was programmed for works on the entity's
   * table, and without one returns no rows.
   */
  public static function execute(FakeAction $action): Result {
    self::$actions[] = $action;
    $key = $action->entity . '.' . $action->action;
    if (!isset(self::$responses[$key]) && isset(self::$tables[$action->entity])) {
      return self::runOnTable($action);
    }
    $response = self::$responses[$key] ?? [];
    if ($response instanceof \Closure) {
      $response = $response($action);
    }
    if ($response instanceof \Throwable) {
      throw $response;
    }
    return $response instanceof Result ? $response : new Result($response ?? []);
  }

  /**
   * Runs a get, create, update or delete on an entity's table.
   */
  private static function runOnTable(FakeAction $action): Result {
    $rows = &self::$tables[$action->entity];
    if ($action->action === 'create') {
      $row = $action->values();
      $row['id'] = max([0, ...array_map('intval', array_column($rows, 'id'))]) + 1;
      $rows[] = $row;
      return new Result([$row]);
    }

    $matching = array_keys(array_filter($rows, static fn (array $row): bool => self::matches($row, $action)));
    if ($action->action === 'update') {
      foreach ($matching as $index) {
        $rows[$index] = array_merge($rows[$index], $action->values());
      }
      return new Result(array_map(static fn (int $index): array => $rows[$index], $matching));
    }
    if ($action->action === 'delete') {
      $deleted = array_map(static fn (int $index): array => $rows[$index], $matching);
      $rows = array_values(array_diff_key($rows, array_flip($matching)));
      return new Result($deleted);
    }
    if ($action->action !== 'get') {
      throw new \LogicException("The fake table of {$action->entity} has no action {$action->action}.");
    }

    $found = array_map(static fn (int $index): array => $rows[$index], $matching);
    foreach (array_reverse($action->argumentsOf('addOrderBy')) as $order_by) {
      $field = $order_by[0];
      $direction = strtoupper($order_by[1] ?? 'ASC') === 'DESC' ? -1 : 1;
      usort($found, static fn (array $a, array $b): int => $direction * (($a[$field] ?? NULL) <=> ($b[$field] ?? NULL)));
    }
    $limits = $action->argumentsOf('setLimit');
    $limit = $limits ? (int) end($limits)[0] : 0;
    if ($limit > 0) {
      $found = array_slice($found, 0, $limit);
    }
    if ($action->argumentsOf('selectRowCount')) {
      return self::count(count($found));
    }
    return new Result($found);
  }

  /**
   * Whether a row meets every condition of a call and each of its clauses.
   */
  private static function matches(array $row, FakeAction $action): bool {
    foreach ($action->where() as [$field, $operator, $value]) {
      if (!self::compare($row[$field] ?? NULL, $operator, $value)) {
        return FALSE;
      }
    }
    foreach ($action->argumentsOf('addClause') as $clauses) {
      $conjunction = array_shift($clauses);
      $met = array_filter($clauses, static fn (array $clause): bool => self::compare($row[$clause[0]] ?? NULL, $clause[1], $clause[2] ?? NULL));
      if ($conjunction === 'OR' ? !$met : count($met) < count($clauses)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Compares a row's value with a condition's, as CiviCRM's API does.
   */
  private static function compare(mixed $actual, string $operator, mixed $value): bool {
    return match ($operator) {
      '=' => $actual == $value,
      '!=', '<>' => $actual != $value,
      'IN' => in_array($actual, (array) $value),
      'NOT IN' => !in_array($actual, (array) $value),
      'CONTAINS' => in_array($value, (array) $actual),
      'IS EMPTY' => $actual === NULL || $actual === '' || $actual === [],
      'LIKE' => (bool) preg_match('/^' . str_replace('%', '.*', preg_quote((string) $value, '/')) . '$/i', (string) $actual),
    };
  }

  /**
   * A result counting rows, as selectRowCount() gives it.
   */
  public static function count(int $count): Result {
    $result = new Result();
    $result->rowCount = $count;
    return $result;
  }

  /**
   * The executed calls of an entity, of one action or of every action.
   *
   * @return \Drupal\Tests\commerce_civicrm\Unit\Fake\FakeAction[]
   */
  public static function calls(string $entity, ?string $action = NULL): array {
    return array_values(array_filter(self::$actions, static fn (FakeAction $call): bool => $call->entity === $entity && ($action === NULL || $call->action === $action)));
  }

  /**
   * The executed calls as "Entity.action", in order.
   */
  public static function callNames(): array {
    return array_map(static fn (FakeAction $call): string => $call->entity . '.' . $call->action, self::$actions);
  }

  /**
   * A CiviCRM setting, for the fake \Civi::settings().
   */
  public static function setting(string $name): mixed {
    if (self::$settings instanceof \Throwable) {
      throw self::$settings;
    }
    return self::$settings[$name] ?? NULL;
  }

}
