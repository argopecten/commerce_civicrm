<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Schema;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the install, update, uninstall and requirements hooks.
 */
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class InstallHooksTest extends CivicrmUnitTestBase {

  /**
   * The container the hooks reach through \Drupal.
   */
  protected ContainerBuilder $container;

  /**
   * What the hooks did, in order.
   */
  protected array $done = [];

  /**
   * The messages shown: [type, message].
   */
  protected array $messages = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!function_exists('t')) {
      require_once $this->root . '/core/includes/bootstrap.inc';
    }
    require_once dirname(__DIR__, 3) . '/commerce_civicrm.module';
    require_once dirname(__DIR__, 3) . '/commerce_civicrm.install';

    $this->container = new ContainerBuilder();
    $this->container->set('string_translation', $this->getStringTranslationStub());
    $this->container->set('logger.factory', $this->loggerFactory());
    $messenger = $this->createMock(MessengerInterface::class);
    foreach (['addMessage' => 'status', 'addError' => 'error'] as $method => $type) {
      $messenger->method($method)->willReturnCallback(function ($message) use ($type, $messenger) {
        $this->messages[] = [$type, (string) $message];
        return $messenger;
      });
    }
    $this->container->set('messenger', $messenger);
    \Drupal::setContainer($this->container);
  }

  /**
   * The CivicrmHelper in the container.
   *
   * @param array $returns
   *   What its methods return, by method; a Throwable to throw.
   */
  protected function helper(array $returns): void {
    $helper = $this->createMock(CivicrmHelper::class);
    foreach ($returns as $method => $return) {
      $helper->method($method)->willReturnCallback(function () use ($method, $return) {
        $this->done[] = "helper $method";
        if ($return instanceof \Throwable) {
          throw $return;
        }
        return $return;
      });
    }
    $this->container->set('commerce_civicrm.civicrm_helper', $helper);
  }

  /**
   * The entity services: field storages, product types and profiles.
   *
   * @param array $loaded
   *   The config entities the storages load, by "entity type:id".
   * @param array $bundles
   *   The product types.
   * @param array $profile_ids
   *   The ids of the profiles that exist.
   */
  protected function entityServices(array $loaded = [], array $bundles = [], array $profile_ids = []): void {
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnCallback(function (string $type) use ($loaded, $profile_ids): EntityStorageInterface {
      $storage = $this->createMock(EntityStorageInterface::class);
      $storage->method('load')->willReturnCallback(function (string $id) use ($type, $loaded) {
        if (!isset($loaded["$type:$id"])) {
          return NULL;
        }
        $entity = $this->createMock(ConfigEntityInterface::class);
        $entity->method('delete')->willReturnCallback(function () use ($type, $id): void {
          $this->done[] = "delete $type $id";
        });
        return $entity;
      });
      $storage->method('create')->willReturnCallback(function (array $values) use ($type) {
        $entity = $this->createMock(ConfigEntityInterface::class);
        $entity->method('save')->willReturnCallback(function () use ($type, $values): int {
          $this->done[] = "create $type " . ($values['bundle'] ?? $values['field_name']);
          return 1;
        });
        return $entity;
      });
      $query = $this->createMock(QueryInterface::class);
      $query->method('accessCheck')->willReturnSelf();
      $query->method('condition')->willReturnCallback(function (string $field, array $ids, string $operator) use ($query, $profile_ids) {
        $this->done[] = "profile query $field $operator " . implode(',', $ids);
        return $query;
      });
      $query->method('execute')->willReturn(array_combine(array_map('strval', $profile_ids), array_map('strval', $profile_ids)));
      $storage->method('getQuery')->willReturn($query);
      return $storage;
    });
    $this->container->set('entity_type.manager', $entity_type_manager);

    $bundle_info = $this->createMock(EntityTypeBundleInfoInterface::class);
    $bundle_info->method('getBundleInfo')->with('commerce_product')->willReturn(array_fill_keys($bundles, []));
    $this->container->set('entity_type.bundle.info', $bundle_info);
  }

  /**
   * The database, with magyar_hang's link table or without it.
   *
   * @param array|null $rows
   *   The table's rows, [profile id, Address id]; NULL for no table.
   */
  protected function database(?array $rows): void {
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->with('custom_civicrm_address_relations')->willReturn($rows !== NULL);
    $schema->method('dropTable')->willReturnCallback(function (string $table): bool {
      $this->done[] = "drop $table";
      return TRUE;
    });
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAll')->willReturn(array_map(static fn (array $row): object => (object) ['profile_address_id' => (string) $row[0], 'civicrm_address_id' => (string) $row[1]], $rows ?? []));
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->with('t', ['profile_address_id', 'civicrm_address_id'])->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($schema);
    $database->method('select')->with('custom_civicrm_address_relations', 't')->willReturn($select);
    $this->container->set('database', $database);
  }

  /**
   * The contact sync, recording the links it is given.
   */
  protected function contactSync(?\Throwable $failure = NULL): void {
    $sync = $this->createMock(ContactSync::class);
    $sync->method('addAddressLinks')->willReturnCallback(function (array $links) use ($failure): void {
      $this->done[] = 'links ' . json_encode($links);
      if ($failure) {
        throw $failure;
      }
    });
    $this->container->set('commerce_civicrm.contact_sync', $sync);
  }

  /**
   * The status report rows.
   */
  public function testRuntimeRequirements(): void {
    $rows = static fn (array $requirements): array => array_map(static fn (array $row): array => [$row['severity'], (string) $row['value'], (string) $row['description']], $requirements);

    $this->assertSame(['commerce_civicrm_civicrm' => [RequirementSeverity::Error, 'Not available', 'CiviCRM module is required but not enabled.']], $rows(commerce_civicrm_runtime_requirements()));

    $this->container->set('civicrm', new \stdClass());
    $this->helper(['isAvailable' => TRUE]);
    $this->assertSame(['commerce_civicrm_status' => [RequirementSeverity::OK, 'Available', 'CiviCRM is properly configured and available.']], $rows(commerce_civicrm_runtime_requirements()));
    $this->helper(['isAvailable' => FALSE]);
    $this->assertSame(['commerce_civicrm_status' => [RequirementSeverity::Warning, 'Not accessible', 'CiviCRM is not properly configured or not accessible.']], $rows(commerce_civicrm_runtime_requirements()));
    $this->helper(['isAvailable' => new \CRM_Core_Exception('no database')]);
    $this->assertSame(['commerce_civicrm_status' => [RequirementSeverity::Error, 'Error', 'Error checking CiviCRM status: no database']], $rows(commerce_civicrm_runtime_requirements()));
    $this->assertSame('Commerce CiviCRM - CiviCRM Status', (string) commerce_civicrm_runtime_requirements()['commerce_civicrm_status']['title']);
  }

  /**
   * Puts the config, caches and field manager the uninstall reaches in place.
   */
  protected function uninstallServices(bool $views): void {
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('getEditable')->willReturnCallback(function (string $name): Config {
      $config = $this->createMock(Config::class);
      $config->method('isNew')->willReturn($name === 'views.view.commerce_civicrm_my_orders');
      $config->method('delete')->willReturnCallback(function () use ($name, $config) {
        $this->done[] = "delete config $name";
        return $config;
      });
      return $config;
    });
    $this->container->set('config.factory', $config_factory);
    foreach (['discovery', 'config'] as $bin) {
      $cache = $this->createMock(CacheBackendInterface::class);
      $cache->method('deleteAll')->willReturnCallback(function () use ($bin): void {
        $this->done[] = "clear cache $bin";
      });
      $this->container->set("cache.$bin", $cache);
    }
    if ($views) {
      $this->container->set('views.executable', new \stdClass());
    }
    $field_manager = $this->createMock(EntityFieldManagerInterface::class);
    $field_manager->method('clearCachedFieldDefinitions')->willReturnCallback(function (): void {
      $this->done[] = 'clear field definitions';
    });
    $this->container->set('entity_field.manager', $field_manager);
  }

  /**
   * The uninstall removes the config, the fields and the CiviCRM custom groups.
   */
  public function testUninstall(): void {
    $this->uninstallServices(TRUE);
    $this->entityServices([
      'field_config:commerce_product.ebook.field_civicrm' => TRUE,
      'field_storage_config:commerce_product.field_civicrm' => TRUE,
    ], ['ebook', 'book']);
    $this->helper(['initialize' => TRUE]);
    FakeCivicrm::table('CustomGroup', [['id' => 1, 'name' => 'Commerce_Order'], ['id' => 2, 'name' => 'Commerce_Profile'], ['id' => 3, 'name' => 'Other']]);

    commerce_civicrm_uninstall();

    $this->assertSame([
      'delete config commerce_civicrm.settings',
      'delete field_config commerce_product.ebook.field_civicrm',
      'delete field_storage_config commerce_product.field_civicrm',
      'helper initialize',
      'clear cache discovery',
      'clear cache config',
      'clear field definitions',
    ], $this->done);
    $this->assertSame([3 => ['id' => 3, 'name' => 'Other']], FakeCivicrm::rows('CustomGroup'));
    $this->assertSame([['views_invalidate_cache', []]], FakeCivicrm::$functionCalls);
  }

  /**
   * The uninstall without CiviCRM, or with CiviCRM refusing.
   */
  public function testUninstallWithoutCivicrm(): void {
    $this->uninstallServices(FALSE);
    $this->entityServices();
    commerce_civicrm_uninstall();
    $this->helper(['initialize' => FALSE]);
    commerce_civicrm_uninstall();
    $this->helper(['initialize' => TRUE]);
    FakeCivicrm::on('CustomGroup', 'delete', new \CRM_Core_Exception('refused'));
    commerce_civicrm_uninstall();

    $this->assertSame(['CustomGroup.delete'], FakeCivicrm::callNames());
    $this->assertSame(['Could not remove CiviCRM custom fields during uninstall: refused'], $this->logger->messages('warning'));
    $this->assertSame([], FakeCivicrm::$functionCalls);
  }

  /**
   * The install: the field on every product type, the custom fields.
   */
  public function testInstall(): void {
    $this->entityServices([], ['ebook', 'book']);
    $this->database(NULL);
    $this->helper(['ensureCommerceOrderCustomFields' => TRUE, 'ensureCommerceProfileCustomFields' => TRUE]);
    commerce_civicrm_install();

    $this->assertSame([
      'create field_storage_config field_civicrm',
      'create field_config ebook',
      'create field_storage_config field_civicrm',
      'create field_config book',
      'helper ensureCommerceOrderCustomFields',
      'helper ensureCommerceProfileCustomFields',
    ], $this->done);
    $this->assertSame([
      ['status', 'CiviCRM field added to product types: ebook, book'],
      ['status', 'CiviCRM field has been added to product types: ebook, book. You can now configure CiviCRM integration on product edit forms.'],
    ], $this->messages);
  }

  /**
   * The install on a site without product types, before CiviCRM is there.
   */
  public function testInstallWithoutProductTypesOrCivicrm(): void {
    $this->entityServices();
    $this->database(NULL);
    commerce_civicrm_install();
    $this->assertSame([['status', 'No product types found. The CiviCRM field will be automatically added to new product types as they are created.']], $this->messages);
    $this->assertSame(['CiviCRM helper not available during install — custom fields not provisioned. They will be created on first use.'], $this->logger->messages('warning'));
    $this->assertFalse(_commerce_civicrm_provision_custom_fields());
  }

  /**
   * Update 11001 moves magyar_hang's link rows onto the CiviCRM Addresses.
   */
  public function testUpdate11001(): void {
    $this->entityServices([], [], [11, 12]);
    $this->database([[11, 70], [12, 70], [13, 71], [11, 0]]);
    $this->helper(['ensureCommerceProfileCustomFields' => TRUE]);
    $this->contactSync();

    $this->assertSame('The CiviCRM Addresses link to the customer profiles through Commerce_Profile.profile_id.', commerce_civicrm_update_11001());
    $this->assertSame([
      'helper ensureCommerceProfileCustomFields',
      'profile query profile_id IN 11,12,13',
      'links {"70":[11,12]}',
      'drop custom_civicrm_address_relations',
    ], $this->done);
  }

  /**
   * An empty link table is dropped all the same.
   */
  public function testLinkAddressesEmptyTable(): void {
    $this->entityServices();
    $this->database([]);
    $this->helper(['ensureCommerceProfileCustomFields' => TRUE]);
    $this->contactSync();
    _commerce_civicrm_link_addresses();
    $this->assertSame(['helper ensureCommerceProfileCustomFields', 'links []', 'drop custom_civicrm_address_relations'], $this->done);
  }

  /**
   * The rows are not moved, and the table kept, when CiviCRM cannot take them.
   */
  public function testLinkAddressesRefused(): void {
    $this->entityServices([], [], [11]);
    $this->database([[11, 70]]);
    $failures = [];
    foreach ([
      'no CiviCRM helper' => fn () => NULL,
      'no link field' => fn () => $this->helper(['ensureCommerceProfileCustomFields' => FALSE]),
      'no contact sync' => fn () => $this->helper(['ensureCommerceProfileCustomFields' => TRUE]),
      'CiviCRM refusing' => fn () => $this->contactSync(new \CRM_Core_Exception('refused')),
    ] as $case => $set_up) {
      $set_up();
      try {
        _commerce_civicrm_link_addresses();
        $failures[$case] = NULL;
      }
      catch (\RuntimeException $e) {
        $failures[$case] = $e->getMessage();
      }
    }
    $not_reachable = 'CiviCRM is not reachable: the rows of custom_civicrm_address_relations cannot be moved into Commerce_Profile.profile_id on the CiviCRM Address. The table is left as it is; run the install or the update again.';
    $this->assertSame([
      'no CiviCRM helper' => $not_reachable,
      'no link field' => $not_reachable,
      'no contact sync' => $not_reachable,
      'CiviCRM refusing' => 'Moving the rows of custom_civicrm_address_relations into Commerce_Profile.profile_id failed; the table is left as it is: refused',
    ], $failures);
    $this->assertNotContains('drop custom_civicrm_address_relations', $this->done);
  }

}
