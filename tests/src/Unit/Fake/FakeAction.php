<?php

namespace Drupal\Tests\commerce_civicrm\Unit\Fake;

use Civi\Api4\Generic\Result;

/**
 * A CiviCRM API4 call as the code under test builds it.
 *
 * Every builder method (addWhere, addValue, setValues, addLineItem, ...) is
 * recorded in the order it is called; execute() asks FakeCivicrm for the
 * result.
 */
final class FakeAction {

  /**
   * The builder calls: [method, arguments], in order.
   */
  public array $calls = [];

  public function __construct(
    public readonly string $entity,
    public readonly string $action,
  ) {}

  /**
   * Records a builder call.
   */
  public function __call(string $method, array $arguments): static {
    $this->calls[] = [$method, $arguments];
    return $this;
  }

  /**
   * Runs the call against the programmed CiviCRM.
   */
  public function execute(): Result {
    return FakeCivicrm::execute($this);
  }

  /**
   * The arguments of every call of one builder method.
   */
  public function argumentsOf(string $method): array {
    $arguments = [];
    foreach ($this->calls as [$called, $args]) {
      if ($called === $method) {
        $arguments[] = $args;
      }
    }
    return $arguments;
  }

  /**
   * The conditions: each addWhere() as [field, operator, value].
   */
  public function where(): array {
    return array_map(static fn (array $args): array => [$args[0], $args[1], $args[2] ?? NULL], $this->argumentsOf('addWhere'));
  }

  /**
   * The value of the first condition on a field; NULL when there is none.
   */
  public function whereValue(string $field): mixed {
    foreach ($this->where() as [$where_field, , $value]) {
      if ($where_field === $field) {
        return $value;
      }
    }
    return NULL;
  }

  /**
   * The values written: addValue(), setValue() and setValues(), in order.
   */
  public function values(): array {
    $values = [];
    foreach ($this->calls as [$method, $args]) {
      if ($method === 'addValue' || $method === 'setValue') {
        $values[$args[0]] = $args[1];
      }
      elseif ($method === 'setValues') {
        $values = array_merge($values, $args[0]);
      }
    }
    return $values;
  }

}
