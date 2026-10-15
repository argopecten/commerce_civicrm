<?php

namespace Drupal\commerce_civicrm\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\user\UserInterface;
use Drupal\commerce_civicrm\Service\CivicrmHelper;

/**
 * Service for looking up the CiviCRM contact of a Drupal user.
 */
class ContactUpdater {

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * Constructs a ContactUpdater object.
   *
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $logger_factory,
    protected readonly CivicrmHelper $civicrmHelper,
  ) {
    $this->logger = $logger_factory->get('commerce_civicrm');
  }

  /**
   * Gets the CiviCRM contact ID for a Drupal user.
   *
   * @param \Drupal\user\UserInterface $user
   *   The Drupal user.
   *
   * @return int|null
   *   The CiviCRM contact ID if found, NULL otherwise.
   */
  public function getContactIdByUser(UserInterface $user): ?int {
    try {
      // Initialize CiviCRM
      if (!$this->civicrmHelper->initialize()) {
        return NULL;
      }

      $result = \Civi\Api4\UFMatch::get(FALSE)
        ->addWhere('uf_id', '=', $user->id())
        ->execute();

      if ($result->count() > 0) {
        return $result->first()['contact_id'];
      }

      $this->logger->warning('No CiviCRM contact found for user @uid', [
        '@uid' => $user->id(),
      ]);
      return NULL;
    } catch (\CRM_Core_Exception $e) {
      $this->logger->error('Error finding CiviCRM contact for user @uid: @error', [
        '@uid' => $user->id(),
        '@error' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

}
