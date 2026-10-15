<?php

namespace Drupal\commerce_civicrm\Hook;

use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Hook\Order\OrderBefore;
use Drupal\user\UserInterface;

/**
 * A WS user account's link to its CiviCRM contact, and its customer profiles.
 *
 * The link is written before the user hooks of the WS module civicrm, which
 * then find it and leave it; the profiles are made after them.
 */
class AccountHooks {

  /**
   * Constructs an AccountHooks object.
   */
  public function __construct(
    protected readonly ContactSync $contactSync,
  ) {}

  /**
   * Implements hook_user_insert(), before the WS module civicrm's.
   *
   * Links the new account to its CiviCRM contact.
   */
  #[Hook('user_insert', order: new OrderBefore(modules: ['civicrm']))]
  public function linkNewAccount(UserInterface $account): void {
    $this->contactSync->linkAccount($account);
  }

  /**
   * Implements hook_user_login(), before the WS module civicrm's.
   *
   * Links an account that has no civicrm_uf_match row yet.
   */
  #[Hook('user_login', order: new OrderBefore(modules: ['civicrm']))]
  public function linkAccountAtLogin(UserInterface $account): void {
    $this->contactSync->linkAccount($account);
  }

  /**
   * Implements hook_user_insert(), after the WS module civicrm's.
   *
   * Makes the new account's customer profiles from its contact's Addresses.
   */
  #[Hook('user_insert', order: new OrderAfter(modules: ['civicrm']))]
  public function profilesOfNewAccount(UserInterface $account): void {
    $this->contactSync->createAccountProfiles($account);
  }

}
