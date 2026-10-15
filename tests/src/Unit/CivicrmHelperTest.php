<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeAction;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the start of CiviCRM, the custom fields and the name lookups.
 */
#[CoversClass(CivicrmHelper::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class CivicrmHelperTest extends CivicrmUnitTestBase {

  /**
   * The CiviCRM service: counts its starts, or fails to start.
   */
  protected object $civicrm;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->civicrm = new class {

      public int $starts = 0;

      public ?\Exception $failure = NULL;

      public function initialize(): void {
        if ($this->failure) {
          throw $this->failure;
        }
        $this->starts++;
      }

    };
  }

  /**
   * Builds the helper on a site with the given modules.
   */
  protected function buildHelper(array $modules = ['civicrm'], bool $with_civicrm = TRUE): CivicrmHelper {
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturnCallback(static fn (string $module): bool => in_array($module, $modules, TRUE));
    return new CivicrmHelper($this->loggerFactory(), $module_handler, $with_civicrm ? $this->civicrm : NULL);
  }

  /**
   * @legacy-covers ::initialize
   * @legacy-covers ::isInMaintenanceMode
   */
  public function testInitialize(): void {
    $this->assertTrue($this->buildHelper()->initialize());
    $this->assertSame(1, $this->civicrm->starts);
    $this->assertSame([], $this->logger->records);
  }

  /**
   * @legacy-covers ::initialize
   */
  public function testInitializeWithoutCivicrm(): void {
    $this->assertFalse($this->buildHelper([])->initialize());
    $this->assertFalse($this->buildHelper(['civicrm'], FALSE)->initialize());
    $this->civicrm->failure = new \RuntimeException('no database');
    $this->assertFalse($this->buildHelper()->initialize());
    $this->assertSame([
      'CiviCRM module not enabled',
      'CiviCRM service not available',
      'Exception while initializing CiviCRM: no database',
    ], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::initialize
   * @legacy-covers ::isInMaintenanceMode
   */
  public function testInitializeInMaintenance(): void {
    FakeCivicrm::$settings = ['environment' => 'Maintenance'];
    $this->assertFalse($this->buildHelper()->initialize());
    $this->assertSame(['CiviCRM is in maintenance mode — deferring API operations'], $this->logger->messages('warning'));
  }

  /**
   * @legacy-covers ::initialize
   * @legacy-covers ::isInMaintenanceMode
   */
  public function testInitializeDuringUpgrade(): void {
    define('CIVICRM_UPGRADE_ACTIVE', TRUE);
    $this->assertFalse($this->buildHelper()->initialize());
    $this->assertSame(['CiviCRM is in maintenance mode — deferring API operations'], $this->logger->messages('warning'));
  }

  /**
   * @legacy-covers ::isInMaintenanceMode
   */
  public function testMaintenanceModeUnknown(): void {
    FakeCivicrm::$settings = new \RuntimeException('settings not ready');
    $this->assertTrue($this->buildHelper()->initialize());
    $this->assertSame(['Unable to check CiviCRM maintenance mode: settings not ready'], $this->logger->messages('debug'));
  }

  /**
   * @legacy-covers ::isAvailable
   */
  public function testIsAvailable(): void {
    $this->assertTrue($this->buildHelper()->isAvailable());
    $this->assertSame([['setLimit', [1]]], FakeCivicrm::calls('Contact', 'get')[0]->calls);

    $this->assertFalse($this->buildHelper([])->isAvailable());

    FakeCivicrm::on('Contact', 'get', new \CRM_Core_Exception('no access'));
    $this->assertFalse($this->buildHelper()->isAvailable());
    $this->assertSame('CiviCRM availability check failed: no access', $this->logger->messages('error')[1]);
  }

  /**
   * @legacy-covers ::isReadyForOperations
   */
  public function testIsReadyForOperations(): void {
    $this->assertTrue($this->buildHelper()->isReadyForOperations());
    $this->assertFalse($this->buildHelper([])->isReadyForOperations());
  }

  /**
   * Programs the custom groups and fields CiviCRM holds.
   */
  protected function customData(array $groups, array $fields): void {
    FakeCivicrm::on('CustomGroup', 'get', static fn (FakeAction $call): array => in_array($call->whereValue('name'), $groups, TRUE) ? [['id' => 1]] : []);
    FakeCivicrm::on('CustomField', 'get', static fn (FakeAction $call): array => array_map(
      static fn (string $name): array => ['id' => $fields[$name], 'name' => $name],
      array_keys($fields),
    ));
    FakeCivicrm::on('CustomField', 'create', static fn (FakeAction $call): array => [['id' => ['commerce_order_id' => 81, 'commerce_payment_id' => 82, 'profile_id' => 83][$call->values()['name']]]]);
  }

  /**
   * @legacy-covers ::ensureCommerceOrderCustomFields
   */
  public function testEnsureCommerceOrderCustomFieldsProvisions(): void {
    $this->customData([], []);

    $this->assertTrue($this->buildHelper()->ensureCommerceOrderCustomFields());
    $this->assertSame([
      'name' => 'Commerce_Order',
      'title' => 'Commerce Order',
      'extends' => 'Contribution',
      'style' => 'Inline',
      'is_active' => TRUE,
      'collapse_display' => TRUE,
    ], FakeCivicrm::calls('CustomGroup', 'create')[0]->values());
    $created = FakeCivicrm::calls('CustomField', 'create');
    $this->assertSame(['commerce_order_id', 'commerce_payment_id'], array_map(static fn (FakeAction $call) => $call->values()['name'], $created));
    $this->assertSame([
      'custom_group_id:name' => 'Commerce_Order',
      'name' => 'commerce_payment_id',
      'label' => 'Commerce Payment ID',
      'data_type' => 'Int',
      'html_type' => 'Text',
      'is_searchable' => TRUE,
      'is_active' => TRUE,
      'is_required' => FALSE,
      'is_view' => TRUE,
    ], $created[1]->values());
    $this->assertSame([
      'Commerce_Order custom group not found — provisioning now.',
      'Provisioned Commerce_Order.commerce_order_id custom field.',
      'Provisioned Commerce_Order.commerce_payment_id custom field.',
    ], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::ensureCommerceOrderCustomFields
   */
  public function testEnsureCommerceOrderCustomFieldsInPlace(): void {
    $this->customData(['Commerce_Order'], ['commerce_order_id' => 81, 'commerce_payment_id' => 82]);
    $this->assertTrue($this->buildHelper()->ensureCommerceOrderCustomFields());
    $this->assertSame(['CustomGroup.get', 'CustomField.get'], FakeCivicrm::callNames());
  }

  /**
   * @legacy-covers ::ensureCommerceOrderCustomFields
   */
  public function testEnsureCommerceOrderCustomFieldsFails(): void {
    $this->assertFalse($this->buildHelper([])->ensureCommerceOrderCustomFields());
    FakeCivicrm::on('CustomGroup', 'get', new \CRM_Core_Exception('refused'));
    $this->assertFalse($this->buildHelper()->ensureCommerceOrderCustomFields());
    $this->assertSame('Failed to ensure Commerce_Order custom fields exist: refused', $this->logger->messages('error')[1]);
  }

  /**
   * @legacy-covers ::ensureCommerceProfileCustomFields
   */
  public function testEnsureCommerceProfileCustomFields(): void {
    $this->customData([], []);
    $this->assertTrue($this->buildHelper()->ensureCommerceProfileCustomFields());
    $this->assertSame('Address', FakeCivicrm::calls('CustomGroup', 'create')[0]->values()['extends']);
    $this->assertSame([
      'custom_group_id:name' => 'Commerce_Profile',
      'name' => 'profile_id',
      'label' => 'Commerce Profile IDs',
      'data_type' => 'Int',
      'html_type' => 'Text',
      'serialize' => 1,
      'is_searchable' => TRUE,
      'is_active' => TRUE,
      'is_required' => FALSE,
      'is_view' => TRUE,
    ], FakeCivicrm::calls('CustomField', 'create')[0]->values());
    $this->assertSame([
      'Commerce_Profile custom group not found — provisioning now.',
      'Provisioned Commerce_Profile.profile_id custom field.',
    ], $this->logger->messages('info'));

    FakeCivicrm::$actions = [];
    $this->customData(['Commerce_Profile'], ['profile_id' => 83]);
    $this->assertTrue($this->buildHelper()->ensureCommerceProfileCustomFields());
    $this->assertSame(['CustomGroup.get', 'CustomField.get'], FakeCivicrm::callNames());
  }

  /**
   * @legacy-covers ::ensureCommerceProfileCustomFields
   */
  public function testEnsureCommerceProfileCustomFieldsFails(): void {
    $this->assertFalse($this->buildHelper([])->ensureCommerceProfileCustomFields());
    FakeCivicrm::on('CustomField', 'get', new \CRM_Core_Exception('refused'));
    $this->assertFalse($this->buildHelper()->ensureCommerceProfileCustomFields());
    $this->assertSame('Failed to ensure Commerce_Profile custom field exists: refused', $this->logger->messages('error')[1]);
  }

  /**
   * Puts the entity services syncDrupalFieldDefinitions() reads in place.
   *
   * The repository adds what it is given to $recorded; the field manager
   * counts its cache clears in $clears.
   */
  protected function entityServices(bool $type_defined, bool $type_installed, array $installed, array $definitions, array &$recorded, int &$clears): void {
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('hasDefinition')->with('civicrm_contribution')->willReturn($type_defined);

    $repository = $this->createMock(EntityLastInstalledSchemaRepositoryInterface::class);
    $repository->method('getLastInstalledDefinition')->willReturn($type_installed ? $this->createMock(EntityTypeInterface::class) : NULL);
    $repository->method('getLastInstalledFieldStorageDefinitions')->willReturn($installed);
    $repository->method('setLastInstalledFieldStorageDefinition')->willReturnCallback(static function (FieldStorageDefinitionInterface $definition) use (&$recorded, $repository) {
      $recorded[] = $definition;
      return $repository;
    });

    $field_manager = $this->createMock(EntityFieldManagerInterface::class);
    $field_manager->method('clearCachedFieldDefinitions')->willReturnCallback(static function () use (&$clears): void {
      $clears++;
    });
    $field_manager->method('getFieldStorageDefinitions')->with('civicrm_contribution')->willReturn($definitions);

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $container->set('entity.last_installed_schema.repository', $repository);
    $container->set('entity_field.manager', $field_manager);
    \Drupal::setContainer($container);
  }

  /**
   * @legacy-covers ::syncDrupalFieldDefinitions
   */
  public function testSyncDrupalFieldDefinitionsRegistersMissing(): void {
    $this->customData(['Commerce_Order'], ['commerce_order_id' => 81, 'commerce_payment_id' => 82]);
    $definition = $this->createMock(FieldStorageDefinitionInterface::class);
    $recorded = [];
    $clears = 0;
    // custom_81 installed; custom_82 missing and defined.
    $this->entityServices(TRUE, TRUE, ['custom_81' => $definition], ['custom_82' => $definition], $recorded, $clears);

    $this->assertTrue($this->buildHelper(['civicrm', 'civicrm_entity'])->ensureCommerceOrderCustomFields());
    $this->assertSame([$definition], $recorded);
    $this->assertSame(2, $clears);
    $this->assertSame(['Registered custom_82 on civicrm_contribution as an installed field definition.'], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::syncDrupalFieldDefinitions
   */
  #[DataProvider('syncSkippedProvider')]
  public function testSyncDrupalFieldDefinitionsSkipped(array $modules, bool $type_defined, bool $type_installed, array $installed, int $expected_clears): void {
    $this->customData(['Commerce_Order'], ['commerce_order_id' => 81, 'commerce_payment_id' => 82]);
    $recorded = [];
    $clears = 0;
    $this->entityServices($type_defined, $type_installed, array_fill_keys($installed, $this->createMock(FieldStorageDefinitionInterface::class)), [], $recorded, $clears);

    $this->assertTrue($this->buildHelper($modules)->ensureCommerceOrderCustomFields());
    $this->assertSame([], $recorded);
    $this->assertSame($expected_clears, $clears);
  }

  public static function syncSkippedProvider(): array {
    return [
      'civicrm_entity not enabled' => [['civicrm'], TRUE, TRUE, [], 0],
      'the entity type not enabled in civicrm_entity' => [['civicrm', 'civicrm_entity'], FALSE, TRUE, [], 0],
      'the entity type not installed yet' => [['civicrm', 'civicrm_entity'], TRUE, FALSE, [], 0],
      'every field installed' => [['civicrm', 'civicrm_entity'], TRUE, TRUE, ['custom_81', 'custom_82'], 0],
      'a missing field the field manager does not define' => [['civicrm', 'civicrm_entity'], TRUE, TRUE, ['custom_81'], 2],
    ];
  }

  /**
   * @legacy-covers ::resolveMembershipTypeId
   * @legacy-covers ::resolveFinancialTypeId
   * @legacy-covers ::resolveGroupId
   * @legacy-covers ::resolveEntityId
   */
  public function testResolveEntityId(): void {
    FakeCivicrm::on('MembershipType', 'get', [['id' => '3']]);
    FakeCivicrm::on('FinancialType', 'get', [['id' => '2']]);
    FakeCivicrm::on('Group', 'get', static fn (FakeAction $call): array => $call->whereValue('title') === 'Newsletter' ? [['id' => '8']] : []);
    $helper = $this->buildHelper();

    $this->assertSame(3, $helper->resolveMembershipTypeId('Print'));
    $this->assertSame([['name', '=', 'Print']], FakeCivicrm::calls('MembershipType', 'get')[0]->where());
    $this->assertSame(2, $helper->resolveFinancialTypeId('Donation'));
    $this->assertSame(8, $helper->resolveGroupId('Newsletter'));
    $this->assertCount(2, FakeCivicrm::calls('Group', 'get'));

    // Cached: no second lookup.
    $this->assertSame(3, $helper->resolveMembershipTypeId('Print'));
    $this->assertCount(1, FakeCivicrm::calls('MembershipType', 'get'));

    // No lookup for an id or for nothing.
    $this->assertSame(5, $helper->resolveEntityId('Group', '5'));
    $this->assertSame(6, $helper->resolveEntityId('Group', 6));
    $this->assertNull($helper->resolveEntityId('Group', NULL));
    $this->assertNull($helper->resolveEntityId('Group', ''));
    $this->assertCount(4, FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::resolveEntityId
   */
  public function testResolveEntityIdNotFound(): void {
    $helper = $this->buildHelper();
    $this->assertNull($helper->resolveEntityId('Group', 'Nobody'));
    $this->assertNull($helper->resolveEntityId('FinancialType', 'Nothing'));
    $this->assertSame([
      'Could not resolve CiviCRM Group reference "Nobody" to an ID.',
      'Could not resolve CiviCRM FinancialType reference "Nothing" to an ID.',
    ], $this->logger->messages('warning'));
    // A name not found is cached too.
    $this->assertNull($helper->resolveEntityId('Group', 'Nobody'));
    $this->assertCount(3, FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::resolveEntityId
   */
  public function testResolveEntityIdFails(): void {
    $this->assertNull($this->buildHelper([])->resolveEntityId('Group', 'Newsletter'));

    FakeCivicrm::on('Group', 'get', new \CRM_Core_Exception('refused'));
    $this->assertNull($this->buildHelper()->resolveEntityId('Group', 'Newsletter'));
    $this->assertSame('Error resolving Group "Newsletter": refused', $this->logger->messages('error')[1]);
  }

  /**
   * @legacy-covers ::getOptionValue
   */
  public function testGetOptionValue(): void {
    FakeCivicrm::on('OptionValue', 'get', static fn (FakeAction $call): array => $call->whereValue('name') === 'barion' ? [['value' => '13']] : []);
    $helper = $this->buildHelper();

    $this->assertSame(13, $helper->getOptionValue('payment_instrument', 'barion'));
    $this->assertSame([['option_group_id:name', '=', 'payment_instrument'], ['name', '=', 'barion']], FakeCivicrm::calls('OptionValue', 'get')[0]->where());
    $this->assertSame(13, $helper->getOptionValue('payment_instrument', 'barion'));
    $this->assertNull($helper->getOptionValue('payment_instrument', 'cash'));
    $this->assertCount(2, FakeCivicrm::$actions);

    $this->assertNull($this->buildHelper([])->getOptionValue('payment_instrument', 'barion'));

    FakeCivicrm::on('OptionValue', 'get', new \CRM_Core_Exception('refused'));
    $this->assertNull($this->buildHelper()->getOptionValue('payment_instrument', 'barion'));
    $this->assertSame('Error looking up option payment_instrument/barion: refused', $this->logger->messages('error')[1]);
  }

  /**
   * @legacy-covers ::getSystemInfo
   */
  public function testGetSystemInfo(): void {
    FakeCivicrm::on('System', 'get', [['version' => '6.18.1']]);
    $this->assertSame([['version' => '6.18.1']], $this->buildHelper()->getSystemInfo());
    $this->assertSame([], $this->buildHelper([])->getSystemInfo());

    FakeCivicrm::on('System', 'get', new \CRM_Core_Exception('refused'));
    $this->assertSame([], $this->buildHelper()->getSystemInfo());
    $this->assertSame('Failed to get CiviCRM system info: refused', $this->logger->messages('error')[1]);
  }

}
