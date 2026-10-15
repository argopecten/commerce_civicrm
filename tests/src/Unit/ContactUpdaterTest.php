<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\ContactUpdater;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the lookup of a WS user account's CiviCRM contact.
 */
#[CoversClass(ContactUpdater::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ContactUpdaterTest extends CivicrmUnitTestBase {

  /**
   * Builds the updater.
   */
  protected function buildUpdater(bool $initialized = TRUE): ContactUpdater {
    return new ContactUpdater($this->createMock(EntityTypeManagerInterface::class), $this->loggerFactory(), $this->civicrmHelper($initialized));
  }

  /**
   * Builds a user account.
   */
  protected function user(): UserInterface {
    $user = $this->createMock(UserInterface::class);
    $user->method('id')->willReturn(7);
    return $user;
  }

  /**
   * @legacy-covers ::getContactIdByUser
   */
  public function testGetContactIdByUser(): void {
    FakeCivicrm::on('UFMatch', 'get', [['contact_id' => 42]]);
    $this->assertSame(42, $this->buildUpdater()->getContactIdByUser($this->user()));
    $this->assertSame([['uf_id', '=', 7]], FakeCivicrm::calls('UFMatch', 'get')[0]->where());
  }

  /**
   * @legacy-covers ::getContactIdByUser
   */
  public function testGetContactIdByUserNone(): void {
    $this->assertNull($this->buildUpdater()->getContactIdByUser($this->user()));
    $this->assertSame(['No CiviCRM contact found for user 7'], $this->logger->messages('warning'));
  }

  /**
   * @legacy-covers ::getContactIdByUser
   */
  public function testGetContactIdByUserWithoutCivicrmOrOnError(): void {
    $this->assertNull($this->buildUpdater(FALSE)->getContactIdByUser($this->user()));
    $this->assertSame([], FakeCivicrm::$actions);

    FakeCivicrm::on('UFMatch', 'get', new \CRM_Core_Exception('refused'));
    $this->assertNull($this->buildUpdater()->getContactIdByUser($this->user()));
    $this->assertSame(['Error finding CiviCRM contact for user 7: refused'], $this->logger->messages('error'));
  }

}
