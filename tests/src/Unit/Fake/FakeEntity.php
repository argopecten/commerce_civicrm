<?php

namespace Drupal\Tests\commerce_civicrm\Unit\Fake;

/**
 * The base of the fake API4 entity classes stubs.php declares.
 *
 * Contact::get(FALSE), Address::update(FALSE), ... each start a FakeAction of
 * the entity named after the class.
 */
abstract class FakeEntity {

  /**
   * Starts a call of an action.
   */
  public static function __callStatic(string $action, array $arguments): FakeAction {
    return new FakeAction(substr(strrchr(static::class, '\\'), 1), $action);
  }

}
