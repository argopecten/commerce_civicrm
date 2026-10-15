<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\BillingOrganizationEvent;
use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\commerce_civicrm\Service\ContactUpdater;
use Drupal\commerce_civicrm\Service\RelationshipUpdater;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\profile\Entity\ProfileInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests which CiviCRM Organization contact a company purchase uses.
 */
#[CoversClass(ContactSync::class)]
#[Group('commerce_civicrm')]
class ContactSyncOrganizationTest extends TestCase {

  /**
   * The match keys of the company's tax number.
   */
  const KEYS = ['12345676', 'HU12345676'];

  /**
   * @legacy-covers ::organizationChoice
   */
  #[DataProvider('organizationChoiceProvider')]
  public function testOrganizationChoice(array $by_tax_number, array $by_name, ?int $expected): void {
    $this->assertSame($expected, ContactSync::organizationChoice($by_tax_number, $by_name, self::KEYS, 'Minta Kft.'));
  }

  public static function organizationChoiceProvider(): array {
    return [
      'by tax number before by name' => [
        [self::byTaxNumber(5, '12345676-1-42', '2026-01-01 10:00:00')],
        [self::byName(9, 'Minta Kft.', '')],
        5,
      ],
      'by tax number in another notation: HU and 8 digits, digits only' => [
        [self::byTaxNumber(5, 'hu12345676 ', '2026-01-01 10:00:00'), self::byTaxNumber(6, '12345676142', '2025-01-01 10:00:00')],
        [],
        5,
      ],
      'several by tax number: the one last changed' => [
        [
          self::byTaxNumber(3, '12345676-1-42', '2026-01-01 10:00:00'),
          self::byTaxNumber(4, 'HU12345676', '2026-03-01 09:00:00'),
          self::byTaxNumber(2, '12345676-2-42', '2025-12-31 23:59:59'),
        ],
        [],
        4,
      ],
      'several by tax number changed at the same time: the oldest' => [
        [
          self::byTaxNumber(8, '12345676-1-42', '2026-03-01 09:00:00'),
          self::byTaxNumber(6, '12345676-1-42', '2026-03-01 09:00:00'),
          self::byTaxNumber(7, '12345676-1-42', '2026-02-01 09:00:00'),
        ],
        [],
        6,
      ],
      'a tax number with other first 8 digits does not fit' => [
        [self::byTaxNumber(5, '87654321-1-42', '2026-01-01 10:00:00')],
        [],
        NULL,
      ],
      'by name among those without a tax number, letter case and spaces aside' => [
        [],
        [self::byName(9, ' minta  KFT. ', '')],
        9,
      ],
      'a name match with a tax number does not count' => [
        [],
        [self::byName(9, 'Minta Kft.', '11111111-1-11')],
        NULL,
      ],
      'another name does not count' => [
        [],
        [self::byName(9, 'Minta Bt.', '')],
        NULL,
      ],
      'several by name: a new contact' => [
        [],
        [self::byName(9, 'Minta Kft.', ''), self::byName(10, 'Minta Kft.', '')],
        NULL,
      ],
      'none: a new contact' => [
        [],
        [],
        NULL,
      ],
    ];
  }

  /**
   * @legacy-covers ::addressContactId
   */
  #[DataProvider('billingAddressContactProvider')]
  public function testBillingAddressContact(bool $company, ?int $organization_id, string $type, ?int $expected): void {
    $this->assertSame($expected, $this->contactSync($company, $organization_id)->billingAddressContact($this->profile(7), $type));
  }

  public static function billingAddressContactProvider(): array {
    return [
      'a company: its Organization contact' => [TRUE, 40, 'Billing', 40],
      'a company CiviCRM does not hold: none, not the buyer' => [TRUE, NULL, 'Billing', NULL],
      'no company: the contact the profile records' => [FALSE, 40, 'Billing', 7],
      'a delivery address: the contact the profile records' => [TRUE, 40, 'Delivery', 7],
    ];
  }

  /**
   * A row found by tax number.
   */
  protected static function byTaxNumber(int $id, string $tax_number, string $modified_date): array {
    return ['id' => $id, 'modified_date' => $modified_date, 'organization_name' => 'Minta Kft.', 'tax_number' => $tax_number];
  }

  /**
   * A row found by name.
   */
  protected static function byName(int $id, string $name, string $tax_number): array {
    return ['id' => $id, 'modified_date' => '2026-01-01 10:00:00', 'organization_name' => $name, 'tax_number' => $tax_number];
  }

  /**
   * A customer profile recording a contact.
   */
  protected function profile(int $contact_id): ProfileInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn(FALSE);
    $field->method('__get')->with('value')->willReturn($contact_id);
    $profile = $this->createMock(ProfileInterface::class);
    $profile->method('hasField')->willReturn(TRUE);
    $profile->method('get')->with(ContactSync::FIELD)->willReturn($field);
    return $profile;
  }

  /**
   * The contact synchronisation, its CiviCRM lookup of the company stubbed.
   *
   * @param bool $company
   *   Whether the site code names a company for the billing profile.
   * @param int|null $organization_id
   *   The Organization contact CiviCRM holds for it.
   */
  protected function contactSync(bool $company, ?int $organization_id): ContactSync {
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(CommerceCivicrmEvents::BILLING_ORGANIZATION, function (BillingOrganizationEvent $event) use ($company): void {
      if ($company) {
        $event->setCompany('Minta Kft.', '12345676-1-42');
        $event->setTaxNumberField('Organization.Tax_Number');
        $event->setMatchKeys(self::KEYS);
      }
    });
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));

    return new class(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(EntityFieldManagerInterface::class),
      $logger_factory,
      $this->createMock(CivicrmHelper::class),
      $this->createMock(ContactUpdater::class),
      $dispatcher,
      $this->createMock(RelationshipUpdater::class),
      $organization_id,
    ) extends ContactSync {

      public function __construct($entity_type_manager, $entity_field_manager, $logger_factory, $civicrm_helper, $contact_updater, $event_dispatcher, $relationship_updater, protected ?int $organizationId) {
        parent::__construct($entity_type_manager, $entity_field_manager, $logger_factory, $civicrm_helper, $contact_updater, $event_dispatcher, $relationship_updater);
      }

      public function resolveOrganization(BillingOrganizationEvent $event): ?int {
        return $event->isCompany() ? $this->organizationId : NULL;
      }

      public function billingAddressContact(ProfileInterface $profile, string $type): ?int {
        return $this->addressContactId($profile, $type);
      }

    };
  }

}
