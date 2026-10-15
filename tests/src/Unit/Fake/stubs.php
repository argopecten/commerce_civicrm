<?php

/**
 * @file
 * The fakes FakeCivicrm::install() declares, in a process of the test's own.
 *
 * The CiviCRM API4 entities the module calls, the CiviCRM globals it reaches,
 * and the functions of other Drupal modules its hooks call.
 */

namespace Civi\Api4 {

  use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeEntity;

  class Activity extends FakeEntity {}
  class Address extends FakeEntity {}
  class Contact extends FakeEntity {}
  class Contribution extends FakeEntity {}
  class CustomField extends FakeEntity {}
  class CustomGroup extends FakeEntity {}
  class Email extends FakeEntity {}
  class Event extends FakeEntity {}
  class FinancialType extends FakeEntity {}
  class Group extends FakeEntity {}
  class GroupContact extends FakeEntity {}
  class LineItem extends FakeEntity {}
  class LocationType extends FakeEntity {}
  class Membership extends FakeEntity {}
  class MembershipStatus extends FakeEntity {}
  class MembershipType extends FakeEntity {}
  class OptionValue extends FakeEntity {}
  class Order extends FakeEntity {}
  class Participant extends FakeEntity {}
  class Payment extends FakeEntity {}
  class Phone extends FakeEntity {}
  class Relationship extends FakeEntity {}
  class RelationshipType extends FakeEntity {}
  class System extends FakeEntity {}
  class UFMatch extends FakeEntity {}

}

namespace {

  use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;

  /**
   * CiviCRM's static entry point: its settings only.
   */
  final class Civi {

    public static function settings(): object {
      return new class {

        public function get(string $name): mixed {
          return FakeCivicrm::setting($name);
        }

      };
    }

  }

  /**
   * CiviCRM's transaction: the rollback mark only.
   */
  final class CRM_Core_Transaction {

    public static function rollbackIfFalse($flag): void {
      FakeCivicrm::$rollbacks[] = $flag;
    }

  }

  /**
   * CiviCRM's configuration: the domain only.
   */
  final class CRM_Core_Config {

    public static function domainID(): int {
      return 1;
    }

  }

  if (!function_exists('_user_mail_notify')) {

    /**
     * The user module's account mail.
     */
    function _user_mail_notify($op, $account) {
      FakeCivicrm::$functionCalls[] = ['_user_mail_notify', [$op, $account]];
      return NULL;
    }

  }

  if (!function_exists('views_invalidate_cache')) {

    /**
     * The views module's cache clear.
     */
    function views_invalidate_cache() {
      FakeCivicrm::$functionCalls[] = ['views_invalidate_cache', []];
    }

  }

}
