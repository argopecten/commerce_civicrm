<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\commerce_civicrm\Service\ContactUpdater;
use Drupal\commerce_civicrm\Service\RelationshipUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_shipping\Entity\ShipmentInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use Drupal\user\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The base of the contact synchronisation tests.
 *
 * Builds ContactSync over the fake CiviCRM API and over profiles, user
 * accounts, orders and shipments held in memory: their storages load them,
 * their entity queries search them, and what is saved or deleted is logged.
 */
abstract class ContactSyncTestBase extends CivicrmUnitTestBase {

  /**
   * Whether customer profiles carry field_civicrm_contact_id.
   */
  protected bool $enabled = TRUE;

  /**
   * Whether CiviCRM starts.
   */
  protected bool $initialized = TRUE;

  /**
   * The CiviCRM contact of the order's customer (ContactUpdater).
   */
  protected ?int $buyerContactId = 5;

  /**
   * Whether the commerce_shipment entity type exists.
   */
  protected bool $shipmentType = TRUE;

  /**
   * The profiles by id.
   *
   * @var \Drupal\profile\Entity\ProfileInterface[]
   */
  protected array $profiles = [];

  /**
   * The state of every profile made, by its object id.
   *
   * @var \ArrayObject[]
   */
  protected array $profileStates = [];

  /**
   * The user accounts by id.
   *
   * @var \Drupal\user\UserInterface[]
   */
  protected array $users = [];

  /**
   * The ids of the buyer's earlier orders the order query finds.
   */
  protected array $orderIds = [];

  /**
   * The shipments of those orders by id.
   */
  protected array $shipmentEntities = [];

  /**
   * What was saved and deleted, in order: 'save profile 3', ...
   */
  protected array $log = [];

  /**
   * The events dispatched: [name, event].
   */
  protected array $events = [];

  /**
   * The calls of the relationship service: [method, arguments].
   */
  protected array $relationships = [];

  /**
   * The id the next new profile takes when saved.
   */
  protected int $nextProfileId = 500;

  /**
   * The event dispatcher.
   */
  protected EventDispatcher $dispatcher;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->dispatcher = new EventDispatcher();
    foreach ((new \ReflectionClass(CommerceCivicrmEvents::class))->getConstants() as $name) {
      $this->dispatcher->addListener($name, function (object $event) use ($name): void {
        $this->events[] = [$name, $event];
      }, -100);
    }
  }

  /**
   * The events of one name dispatched.
   */
  protected function eventsOf(string $name): array {
    return array_values(array_map(static fn (array $entry) => $entry[1], array_filter($this->events, static fn (array $entry): bool => $entry[0] === $name)));
  }

  /**
   * Builds the contact synchronisation.
   */
  protected function contactSync(): ContactSync {
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnCallback(fn (string $type): EntityStorageInterface => match ($type) {
      'profile' => $this->profileStorage(),
      'user' => $this->userStorage(),
      'commerce_order' => $this->storage(fn () => $this->orderIds),
      'commerce_shipment' => $this->storage(fn () => array_combine(array_keys($this->shipmentEntities), array_keys($this->shipmentEntities)), fn (array $ids): array => array_intersect_key($this->shipmentEntities, array_flip($ids))),
    });
    $entity_type_manager->method('hasDefinition')->willReturnCallback(fn (string $type): bool => $type === 'commerce_shipment' && $this->shipmentType);

    $field_manager = $this->createMock(EntityFieldManagerInterface::class);
    $field_manager->method('getFieldDefinitions')->willReturnCallback(fn (string $type, string $bundle): array => $type === 'profile' && $bundle === 'customer' && $this->enabled
      ? [ContactSync::FIELD => $this->createMock(FieldDefinitionInterface::class)]
      : []);

    $contact_updater = $this->createMock(ContactUpdater::class);
    $contact_updater->method('getContactIdByUser')->willReturnCallback(fn () => $this->buyerContactId);

    $relationships = $this->createMock(RelationshipUpdater::class);
    foreach (['write', 'relate'] as $method) {
      $relationships->method($method)->willReturnCallback(function (...$arguments) use ($method, &$sync): void {
        $this->relationships[] = [$method, $arguments, $sync->isWriting()];
      });
    }

    // Whether CiviCRM starts is read at each start.
    $helper = $this->createMock(CivicrmHelper::class);
    $helper->method('initialize')->willReturnCallback(fn (): bool => $this->initialized);

    $sync = new ContactSync(
      $entity_type_manager,
      $field_manager,
      $this->loggerFactory(),
      $helper,
      $contact_updater,
      $this->dispatcher,
      $relationships,
    );
    $sync->setStringTranslation($this->getStringTranslationStub());
    return $sync;
  }

  /**
   * An entity query whose result a callback gives from its conditions.
   *
   * @param \Closure $execute
   *   Takes the conditions ([field, value, operator]), the fields that must
   *   exist and whether it counts; returns the result.
   */
  protected function query(\Closure $execute): QueryInterface {
    $conditions = [];
    $exists = [];
    $count = FALSE;
    $query = $this->createMock(QueryInterface::class);
    foreach (['accessCheck', 'sort', 'range'] as $method) {
      $query->method($method)->willReturnSelf();
    }
    $query->method('condition')->willReturnCallback(function ($field, $value = NULL, $operator = NULL) use (&$conditions, $query) {
      $conditions[] = [$field, $value, $operator];
      return $query;
    });
    $query->method('exists')->willReturnCallback(function ($field) use (&$exists, $query) {
      $exists[] = $field;
      return $query;
    });
    $query->method('count')->willReturnCallback(function () use (&$count, $query) {
      $count = TRUE;
      return $query;
    });
    $query->method('execute')->willReturnCallback(function () use (&$conditions, &$exists, &$count, $execute) {
      return $execute($conditions, $exists, $count);
    });
    return $query;
  }

  /**
   * A storage whose query gives ids and which loads entities by id.
   */
  protected function storage(\Closure $ids, ?\Closure $load_multiple = NULL): EntityStorageInterface {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturnCallback(fn () => $this->query(static fn () => $ids()));
    if ($load_multiple) {
      $storage->method('loadMultiple')->willReturnCallback(static fn (?array $ids = NULL): array => $load_multiple($ids ?? []));
    }
    return $storage;
  }

  /**
   * The profile storage over $profiles.
   */
  protected function profileStorage(): EntityStorageInterface {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(fn ($id) => $this->profiles[(int) $id] ?? NULL);
    $storage->method('loadMultiple')->willReturnCallback(function (?array $ids = NULL): array {
      $loaded = [];
      foreach ($ids ?? [] as $id) {
        if (isset($this->profiles[(int) $id])) {
          $loaded[(int) $id] = $this->profiles[(int) $id];
        }
      }
      return $loaded;
    });
    $storage->method('create')->willReturnCallback(fn (array $values): ProfileInterface => $this->profile(NULL, [], [
      'bundle' => $values['type'],
      'uid' => (int) $values['uid'],
      'has' => ['address', ContactSync::FIELD],
      'created' => $values,
    ]));
    $storage->method('getQuery')->willReturnCallback(fn () => $this->query(function (array $conditions, array $exists): array {
      $ids = [];
      foreach ($this->profiles as $id => $profile) {
        $state = $this->stateOf($profile);
        foreach ($conditions as [$field, $value]) {
          $actual = match ($field) {
            'type' => $state['bundle'],
            'uid' => $state['uid'],
            'status' => TRUE,
            default => $state['fields'][$field] ?? NULL,
          };
          if ($actual != $value) {
            continue 2;
          }
        }
        foreach ($exists as $field) {
          if (!in_array($field, $state['has'], TRUE) || ($state['fields'][$field] ?? NULL) === NULL) {
            continue 2;
          }
        }
        $ids[$id] = $id;
      }
      return $ids;
    }));
    return $storage;
  }

  /**
   * The user storage over $users.
   */
  protected function userStorage(): EntityStorageInterface {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(fn ($id) => $this->users[(int) $id] ?? NULL);
    $storage->method('loadMultiple')->willReturnCallback(fn (?array $ids = NULL): array => array_intersect_key($this->users, array_flip(array_map('intval', $ids ?? []))));
    $storage->method('getQuery')->willReturnCallback(fn () => $this->query(function (array $conditions): int {
      $count = 0;
      foreach ($this->users as $id => $user) {
        if (!$user instanceof UserInterface) {
          continue;
        }
        foreach ($conditions as [$field, $value, $operator]) {
          $met = match ($field) {
            'mail' => mb_strtolower((string) $user->getEmail()) === mb_strtolower((string) $value),
            'uid' => $operator === 'NOT IN' ? !in_array($id, $value) : $id == $value,
          };
          if (!$met) {
            continue 2;
          }
        }
        $count++;
      }
      return $count;
    }));
    return $storage;
  }

  /**
   * The state of a profile made by profile().
   */
  protected function stateOf(ProfileInterface $profile): \ArrayObject {
    return $this->profileStates[spl_object_id($profile)];
  }

  /**
   * Makes a profile held in memory.
   *
   * @param int|null $id
   *   The id; NULL for a profile not saved yet.
   * @param array $fields
   *   The field values: 'address' (the address item), the recorded contact
   *   (ContactSync::FIELD), ...
   * @param array $options
   *   'uid' (the owner, default 7), 'bundle' (default 'customer'), 'data',
   *   'has' (the fields it has; default those given, the recorded contact's
   *   and the address), 'equal' (what equalToProfile() answers).
   */
  protected function profile(?int $id, array $fields = [], array $options = []): ProfileInterface {
    $state = new \ArrayObject($options + [
      'id' => $id,
      'uid' => 7,
      'bundle' => 'customer',
      'data' => [],
      'has' => array_unique([...array_keys($fields), 'address', ContactSync::FIELD]),
      'equal' => TRUE,
      'fields' => $fields,
      'populated_from' => NULL,
      'compared_fields' => NULL,
    ]);
    $state['id'] = $id;
    $state['fields'] = $fields;

    $profile = $this->createMock(ProfileInterface::class);
    $this->profileStates[spl_object_id($profile)] = $state;
    if ($id !== NULL) {
      $this->profiles[$id] = $profile;
    }

    $profile->method('id')->willReturnCallback(static fn () => $state['id']);
    $profile->method('bundle')->willReturnCallback(static fn () => $state['bundle']);
    $profile->method('getOwnerId')->willReturnCallback(static fn () => $state['uid']);
    $profile->method('hasField')->willReturnCallback(static fn (string $name): bool => in_array($name, $state['has'], TRUE));
    $profile->method('get')->willReturnCallback(fn (string $name): FieldItemListInterface => $this->fieldList($state, $name));
    $profile->method('set')->willReturnCallback(static function (string $name, $value) use ($state, $profile) {
      $fields = $state['fields'];
      $fields[$name] = $value;
      $state['fields'] = $fields;
      return $profile;
    });
    $profile->method('getData')->willReturnCallback(static fn ($key, $default = NULL) => $state['data'][$key] ?? $default);
    $profile->method('setData')->willReturnCallback(static function ($key, $value) use ($state, $profile) {
      $data = $state['data'];
      $data[$key] = $value;
      $state['data'] = $data;
      return $profile;
    });
    $profile->method('unsetData')->willReturnCallback(static function ($key) use ($state, $profile) {
      $data = $state['data'];
      unset($data[$key]);
      $state['data'] = $data;
      return $profile;
    });
    $profile->method('save')->willReturnCallback(function () use ($state, $profile): int {
      if ($state['id'] === NULL) {
        $state['id'] = $this->nextProfileId++;
        $this->profiles[$state['id']] = $profile;
      }
      $this->log[] = 'save profile ' . $state['id'];
      return 1;
    });
    $profile->method('delete')->willReturnCallback(function () use ($state): void {
      $this->log[] = 'delete profile ' . $state['id'];
      unset($this->profiles[$state['id']]);
    });
    $profile->method('populateFromProfile')->willReturnCallback(function (ProfileInterface $other) use ($state, $profile) {
      $state['populated_from'] = $other->id();
      $state['fields'] = array_merge($state['fields'], $this->stateOf($other)['fields']);
      return $profile;
    });
    $profile->method('equalToProfile')->willReturnCallback(static function (ProfileInterface $other, array $field_names = []) use ($state): bool {
      $state['compared_fields'] = $field_names;
      return $state['equal'];
    });
    $profile->method('getFieldDefinitions')->willReturnCallback(function () use ($state): array {
      $definitions = ['uid' => $this->createMock(BaseFieldDefinition::class)];
      foreach ($state['has'] as $name) {
        $definitions[$name] = $this->createMock(FieldDefinitionInterface::class);
      }
      return $definitions;
    });
    return $profile;
  }

  /**
   * A field of a profile, reading and writing the profile's state.
   */
  protected function fieldList(\ArrayObject $state, string $name): FieldItemListInterface {
    $value = static fn () => $state['fields'][$name] ?? NULL;
    $item = $this->createMock(FieldItemInterface::class);
    $item->method('getValue')->willReturnCallback($value);
    $item->method('setValue')->willReturnCallback(static function ($new_value) use ($state, $name, $item) {
      $fields = $state['fields'];
      $fields[$name] = $new_value;
      $state['fields'] = $fields;
      return $item;
    });

    $list = $this->createMock(FieldItemListInterface::class);
    $list->method('isEmpty')->willReturnCallback(static fn (): bool => in_array($value(), [NULL, '', []], TRUE));
    $list->method('first')->willReturn($item);
    $list->method('__get')->willReturnCallback($value);
    $list->method('__isset')->willReturnCallback(static fn (): bool => $value() !== NULL);
    return $list;
  }

  /**
   * Makes a user account held in memory.
   *
   * @param int $id
   *   The id.
   * @param string $email
   *   The e-mail.
   * @param string|null|false $original_email
   *   The e-mail before the save being handled; FALSE for no original.
   */
  protected function user(int $id, string $email, string|null|false $original_email = FALSE): UserInterface {
    $state = new \ArrayObject(['email' => $email]);
    $user = $this->createMock(UserInterface::class);
    $user->method('id')->willReturn($id);
    $user->method('isAnonymous')->willReturn($id === 0);
    $user->method('getEmail')->willReturnCallback(static fn () => $state['email']);
    $user->method('setEmail')->willReturnCallback(static function ($email) use ($state, $user) {
      $state['email'] = $email;
      return $user;
    });
    $user->method('save')->willReturnCallback(function () use ($id): int {
      $this->log[] = 'save user ' . $id;
      return 2;
    });
    $user->method('getOriginal')->willReturn($original_email === FALSE ? NULL : $this->user($id, (string) $original_email));
    if ($id) {
      $this->users[$id] = $user;
    }
    return $user;
  }

  /**
   * Makes an order.
   *
   * @param \Drupal\profile\Entity\ProfileInterface|null $billing_profile
   *   The billing profile.
   * @param \Drupal\profile\Entity\ProfileInterface[]|null $shipping_profiles
   *   The shipping profile of each shipment; NULL for an order without the
   *   shipments field.
   * @param \Drupal\user\UserInterface|null|false $customer
   *   The customer; FALSE for the account of user 7.
   */
  protected function order(?ProfileInterface $billing_profile, ?array $shipping_profiles = [], UserInterface|null|false $customer = FALSE): OrderInterface {
    if ($customer === FALSE) {
      $customer = $this->users[7] ?? $this->user(7, 'anna@example.com');
    }
    $shipments = array_map(fn (?ProfileInterface $profile): ShipmentInterface => $this->shipment($profile), $shipping_profiles ?? []);
    $shipments_field = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $shipments_field->method('referencedEntities')->willReturn($shipments);

    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn(42);
    $order->method('getBillingProfile')->willReturn($billing_profile);
    $order->method('getCustomer')->willReturn($customer);
    $order->method('getCustomerId')->willReturn($customer ? $customer->id() : 0);
    $order->method('hasField')->willReturnCallback(static fn (string $name): bool => $name === 'shipments' && $shipping_profiles !== NULL);
    $order->method('get')->with('shipments')->willReturn($shipments_field);
    return $order;
  }

  /**
   * Makes a shipment to a profile.
   */
  protected function shipment(?ProfileInterface $profile): ShipmentInterface {
    $reference = $this->createMock(FieldItemListInterface::class);
    $reference->method('__get')->with('target_id')->willReturn($profile?->id());
    $shipment = $this->createMock(ShipmentInterface::class);
    $shipment->method('getShippingProfile')->willReturn($profile);
    $shipment->method('get')->with('shipping_profile')->willReturn($reference);
    return $shipment;
  }

  /**
   * Programs whether CiviCRM carries the Address link field.
   */
  protected function addressLink(bool $ready = TRUE): void {
    FakeCivicrm::on('CustomField', 'get', FakeCivicrm::count($ready ? 1 : 0));
  }

  /**
   * An address item.
   */
  protected static function address(string $given_name = 'Anna', string $family_name = 'Kiss', array $values = []): array {
    return $values + [
      'country_code' => 'HU',
      'postal_code' => '1011',
      'locality' => 'Budapest',
      'address_line1' => 'Fő utca 1.',
      'given_name' => $given_name,
      'family_name' => $family_name,
    ];
  }

  /**
   * A CiviCRM Address row.
   */
  protected static function crmAddress(int $id, int $contact_id, string $type, array $values = []): array {
    return $values + [
      'id' => $id,
      'contact_id' => $contact_id,
      'location_type_id:name' => $type,
      'is_primary' => FALSE,
      'is_billing' => FALSE,
      'street_address' => 'Fő utca 1.',
      'city' => 'Budapest',
      'postal_code' => '1011',
      'country_id:name' => 'HU',
      ContactSync::ADDRESS_LINK => NULL,
    ];
  }

}
