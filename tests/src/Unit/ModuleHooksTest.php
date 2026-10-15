<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\AccountProvisioning;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\commerce_civicrm\Service\ProductFormHelper;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\Display\EntityDisplayInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use Drupal\user\UserFloodControlInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the hooks and form handlers of commerce_civicrm.module.
 */
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ModuleHooksTest extends CivicrmUnitTestBase {

  /**
   * The container the hooks reach through \Drupal.
   */
  protected ContainerBuilder $container;

  /**
   * The calls the hooks made on the module's services: [service, method, args].
   */
  protected array $calls = [];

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
   * A mock of a module service recording the calls of the given methods.
   *
   * @param string $class
   *   The service class.
   * @param string $id
   *   The service id, under which it is put in the container.
   * @param array $returns
   *   What a method returns, by method name.
   */
  protected function service(string $class, string $id, array $methods, array $returns = []): object {
    $service = $this->createMock($class);
    foreach ($methods as $method) {
      $service->method($method)->willReturnCallback(function (...$arguments) use ($id, $method, $returns) {
        $this->calls[] = [$id, $method, $arguments];
        $return = $returns[$method] ?? NULL;
        return $return instanceof \Closure ? $return(...$arguments) : $return;
      });
    }
    $this->container->set($id, $service);
    return $service;
  }

  /**
   * The contact sync in the container.
   */
  protected function contactSync(array $returns = []): void {
    $this->service(ContactSync::class, 'commerce_civicrm.contact_sync', [
      'afterEmailChange', 'afterAddressChange', 'pushOrganizationToProfiles', 'pushContactToProfiles',
      'afterCustomValues', 'beforeEmailChange', 'beforeAddressChange', 'trashRefusal', 'onMerge',
      'afterEmailCommit', 'validateEmailForm', 'writeAccountEmail', 'onAccountUpdate', 'onProfileDelete',
      'writeAddressBookEdit',
    ], $returns + ['validateEmailForm' => [], 'trashRefusal' => NULL]);
  }

  /**
   * The methods called on the module's services: "service.method".
   */
  protected function called(): array {
    return array_map(static fn (array $call): string => substr(strrchr($call[0], '.'), 1) . '.' . $call[1], $this->calls);
  }

  /**
   * The help page.
   */
  public function testHelp(): void {
    $route_match = $this->createMock(RouteMatchInterface::class);
    $help = commerce_civicrm_help('help.page.commerce_civicrm', $route_match);
    $this->assertStringStartsWith('<h3>About</h3><p>The Commerce CiviCRM module provides', $help);
    $this->assertStringContainsString('<h3>Troubleshooting</h3>', $help);
    $this->assertSame('', commerce_civicrm_help('system.admin', $route_match));
  }

  /**
   * The product form: the CiviCRM section and its submit handler.
   */
  public function testProductForm(): void {
    $this->service(ProductFormHelper::class, 'commerce_civicrm.product_form_helper', ['alterProductForm', 'submitProductForm']);
    $form = [];
    $form_state = new FormState();
    commerce_civicrm_form_commerce_product_form_alter($form, $form_state, 'commerce_product_default_edit_form');
    commerce_civicrm_product_form_submit($form, $form_state);
    $this->assertSame(['product_form_helper.alterProductForm', 'product_form_helper.submitProductForm'], $this->called());
    $this->assertSame('commerce_product_default_edit_form', $this->calls[0][2][2]);
  }

  /**
   * Puts the entity storages the field helpers use in place.
   *
   * @param array $loaded
   *   The entities the storages load, by "entity type:id"; missing ones load
   *   nothing.
   * @param \Exception|null $failure
   *   What loading the field of a bundle named 'broken' throws.
   */
  protected function fieldStorages(array $loaded, ?\Exception $failure = NULL): void {
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnCallback(function (string $type) use ($loaded, $failure): EntityStorageInterface {
      $storage = $this->createMock(EntityStorageInterface::class);
      $storage->method('load')->willReturnCallback(static function (string $id) use ($type, $loaded, $failure) {
        if ($failure && str_contains($id, '.broken.')) {
          throw $failure;
        }
        return $loaded["$type:$id"] ?? NULL;
      });
      $storage->method('create')->willReturnCallback(function (array $values) use ($type): EntityInterface {
        $entity = $this->createMock(ConfigEntityInterface::class);
        $entity->method('save')->willReturnCallback(function () use ($type, $values): int {
          $this->calls[] = ['entity', "save $type", [$values]];
          return 1;
        });
        return $entity;
      });
      return $storage;
    });
    $this->container->set('entity_type.manager', $entity_type_manager);
  }

  /**
   * A form or view display that records the components removed.
   */
  protected function display(string $name): EntityDisplayInterface {
    $display = $this->createMock(EntityDisplayInterface::class);
    $display->method('removeComponent')->willReturnCallback(function (string $component) use ($name, $display) {
      $this->calls[] = ['entity', "remove $component from $name", []];
      return $display;
    });
    $display->method('save')->willReturnCallback(function () use ($name): int {
      $this->calls[] = ['entity', "save $name", []];
      return 2;
    });
    return $display;
  }

  /**
   * A new product type gets the CiviCRM field, hidden on its displays.
   */
  public function testProductTypeInsert(): void {
    $this->fieldStorages([
      'entity_form_display:commerce_product.ebook.default' => $this->display('form display'),
      'entity_view_display:commerce_product.ebook.default' => $this->display('view display'),
    ]);
    $type = $this->createMock(EntityInterface::class);
    $type->method('getEntityTypeId')->willReturn('commerce_product_type');
    $type->method('id')->willReturn('ebook');
    commerce_civicrm_commerce_product_type_insert($type);

    $this->assertSame([
      'save field_storage_config',
      'save field_config',
      'remove field_civicrm from form display',
      'save form display',
      'remove field_civicrm from view display',
      'save view display',
    ], array_column($this->calls, 1));
    $this->assertSame(['field_name' => 'field_civicrm', 'entity_type' => 'commerce_product', 'type' => 'text_long', 'cardinality' => 1, 'settings' => []], $this->calls[0][2][0]);
    $this->assertSame('ebook', $this->calls[1][2][0]['bundle']);
    $this->assertSame(['CiviCRM field added to product type: ebook'], $this->logger->messages('notice'));
    $this->assertSame(['Automatically added CiviCRM field to new product type: ebook'], $this->logger->messages('info'));

    // Another entity type: nothing.
    $other = $this->createMock(EntityInterface::class);
    $other->method('getEntityTypeId')->willReturn('commerce_order_type');
    commerce_civicrm_commerce_product_type_insert($other);
    $this->assertCount(6, $this->calls);
  }

  /**
   * The field already there, the storage already there, no displays.
   */
  public function testAddFieldToProductType(): void {
    $storage = $this->createMock(ConfigEntityInterface::class);
    $this->fieldStorages([
      'field_storage_config:commerce_product.field_civicrm' => $storage,
      'field_config:commerce_product.book.field_civicrm' => $this->createMock(ConfigEntityInterface::class),
    ]);
    $this->assertTrue(commerce_civicrm_add_field_to_product_type('book'));
    $this->assertSame([], $this->calls);

    $this->assertTrue(commerce_civicrm_add_field_to_product_type('ebook'));
    $this->assertSame(['save field_config'], array_column($this->calls, 1));
  }

  /**
   * Every product type gets the field; the ones failing are reported.
   */
  public function testAddFieldToAllProductTypes(): void {
    $this->fieldStorages([], new \RuntimeException('no table'));
    $bundle_info = $this->createMock(EntityTypeBundleInfoInterface::class);
    $bundle_info->method('getBundleInfo')->with('commerce_product')->willReturn(['ebook' => [], 'broken' => []]);
    $this->container->set('entity_type.bundle.info', $bundle_info);

    $this->assertSame(['success' => ['ebook'], 'failed' => ['broken']], commerce_civicrm_add_field_to_all_product_types());
    $this->assertSame([
      ['status', 'CiviCRM field added to product types: ebook'],
      ['error', 'Failed to add CiviCRM field to product types: broken'],
    ], $this->messages);
    $this->assertSame(['Failed to add CiviCRM field to product type broken: no table'], $this->logger->messages('error'));

    // No product types: no message.
    $this->messages = [];
    $empty = $this->createMock(EntityTypeBundleInfoInterface::class);
    $empty->method('getBundleInfo')->willReturn([]);
    $this->container->set('entity_type.bundle.info', $empty);
    $this->assertSame(['success' => [], 'failed' => []], commerce_civicrm_add_field_to_all_product_types());
    $this->assertSame([], $this->messages);

    // The product types cannot be read.
    $failing = $this->createMock(EntityTypeBundleInfoInterface::class);
    $failing->method('getBundleInfo')->willThrowException(new \RuntimeException('no cache'));
    $this->container->set('entity_type.bundle.info', $failing);
    $this->assertSame(['success' => [], 'failed' => ['Error: no cache']], commerce_civicrm_add_field_to_all_product_types());
    $this->assertSame('Failed to add CiviCRM field to all product types: no cache', $this->logger->messages('error')[1]);
  }

  /**
   * CiviCRM's post hook: what each object and operation passes on.
   */
  public function testCivicrmPost(): void {
    $ref = NULL;
    // The service not there yet.
    commerce_civicrm_civicrm_post('edit', 'Individual', 5, $ref);

    $this->contactSync();
    commerce_civicrm_civicrm_post('edit', 'Individual', 0, $ref);
    commerce_civicrm_civicrm_post('edit', 'Household', 5, $ref);
    commerce_civicrm_civicrm_post('create', 'Email', '21', $ref);
    commerce_civicrm_civicrm_post('delete', 'Address', '31', $ref);
    commerce_civicrm_civicrm_post('create', 'Organization', 20, $ref);
    commerce_civicrm_civicrm_post('edit', 'Organization', '20', $ref);
    commerce_civicrm_civicrm_post('edit', 'Individual', '5', $ref);

    $this->assertSame([
      ['commerce_civicrm.contact_sync', 'afterEmailChange', ['create', 21]],
      ['commerce_civicrm.contact_sync', 'afterAddressChange', ['delete', 31]],
      ['commerce_civicrm.contact_sync', 'pushOrganizationToProfiles', [20]],
      ['commerce_civicrm.contact_sync', 'pushContactToProfiles', [5]],
    ], $this->calls);
  }

  /**
   * CiviCRM's custom hook.
   */
  public function testCivicrmCustom(): void {
    $params = [];
    commerce_civicrm_civicrm_custom('edit', 3, 20, $params);
    $this->contactSync();
    commerce_civicrm_civicrm_custom('delete', 3, 20, $params);
    commerce_civicrm_civicrm_custom('edit', 0, 20, $params);
    commerce_civicrm_civicrm_custom('create', 3, 0, $params);
    commerce_civicrm_civicrm_custom('create', '3', '20', $params);
    $this->assertSame([['commerce_civicrm.contact_sync', 'afterCustomValues', [3, 20]]], $this->calls);
  }

  /**
   * CiviCRM's pre hook: e-mails and Addresses noted, trashes refused.
   */
  public function testCivicrmPre(): void {
    $params = ['email' => 'anna@example.com'];
    // The service not there yet.
    commerce_civicrm_civicrm_pre('edit', 'Email', 21, $params);
    commerce_civicrm_civicrm_pre('edit', 'Address', 31, $params);
    commerce_civicrm_civicrm_pre('delete', 'Individual', 5, $params);

    $this->contactSync(['trashRefusal' => static fn (int $id): ?string => $id === 5 ? 'Recorded by the webshop.' : NULL]);
    commerce_civicrm_civicrm_pre('create', 'Email', NULL, $params);
    commerce_civicrm_civicrm_pre('edit', 'Email', '21', $params);
    commerce_civicrm_civicrm_pre('edit', 'Address', '31', $params);
    commerce_civicrm_civicrm_pre('create', 'Address', NULL, $params);
    commerce_civicrm_civicrm_pre('edit', 'Individual', 5, $params);
    commerce_civicrm_civicrm_pre('delete', 'Contribution', 5, $params);
    commerce_civicrm_civicrm_pre('delete', 'Organization', NULL, $params);
    $trash = ['is_deleted' => 1];
    commerce_civicrm_civicrm_pre('edit', 'Household', 6, $trash);

    $this->assertSame([
      ['commerce_civicrm.contact_sync', 'beforeEmailChange', ['create', NULL, $params]],
      ['commerce_civicrm.contact_sync', 'beforeEmailChange', ['edit', 21, $params]],
      ['commerce_civicrm.contact_sync', 'beforeAddressChange', ['edit', 31]],
      ['commerce_civicrm.contact_sync', 'trashRefusal', [6]],
    ], $this->calls);

    foreach ([['delete', []], ['edit', ['is_deleted' => '1']]] as [$op, $values]) {
      try {
        commerce_civicrm_civicrm_pre($op, 'Individual', '5', $values);
        $this->fail('Trashing a contact the webshop records is refused.');
      }
      catch (\CRM_Core_Exception $e) {
        $this->assertSame('Recorded by the webshop.', $e->getMessage());
      }
    }
  }

  /**
   * CiviCRM's merge, post-commit and form validation hooks.
   */
  public function testCivicrmMergeCommitAndForm(): void {
    $data = ['UPDATE x'];
    $fields = ['email' => [1 => ['email' => 'anna@example.com']]];
    $files = [];
    $errors = ['first_name' => 'Required.'];
    $form = new \stdClass();
    $form->_contactId = '5';
    // The service not there yet.
    commerce_civicrm_civicrm_merge('sqls', $data, 5, 6, []);
    commerce_civicrm_civicrm_postCommit('edit', 'Email', 21);
    commerce_civicrm_civicrm_validateForm('CRM_Contact_Form_Contact', $fields, $files, $form, $errors);

    $this->contactSync(['validateEmailForm' => ['email[1][email]' => 'Taken.']]);
    commerce_civicrm_civicrm_merge('batch', $data, 5, 6, []);
    commerce_civicrm_civicrm_merge('sqls', $data, 5, NULL, []);
    commerce_civicrm_civicrm_merge('sqls', $data, '5', '6', NULL);
    commerce_civicrm_civicrm_postCommit('edit', 'Address', 31);
    commerce_civicrm_civicrm_postCommit('edit', 'Email', 21);
    commerce_civicrm_civicrm_validateForm('CRM_Contribute_Form_Contribution', $fields, $files, $form, $errors);
    $no_email_block = [];
    commerce_civicrm_civicrm_validateForm('CRM_Contact_Form_Contact', $no_email_block, $files, $form, $errors);
    $new_contact = new \stdClass();
    commerce_civicrm_civicrm_validateForm('CRM_Contact_Form_Inline_Email', $fields, $files, $new_contact, $errors);
    commerce_civicrm_civicrm_validateForm('CRM_Contact_Form_Inline_Email', $fields, $files, $form, $errors);

    $this->assertSame([
      ['commerce_civicrm.contact_sync', 'onMerge', [['UPDATE x'], 5, 6, []]],
      ['commerce_civicrm.contact_sync', 'afterEmailCommit', []],
      ['commerce_civicrm.contact_sync', 'validateEmailForm', [5, [1 => ['email' => 'anna@example.com']]]],
    ], $this->calls);
    $this->assertSame(['first_name' => 'Required.', 'email[1][email]' => 'Taken.'], $errors);
  }

  /**
   * The user account hooks.
   */
  public function testUserHooks(): void {
    $account = $this->createMock(UserInterface::class);
    // The service not there yet.
    commerce_civicrm_user_insert($account);
    commerce_civicrm_user_login($account);
    commerce_civicrm_user_update($account);

    $this->contactSync();
    commerce_civicrm_user_insert($account);
    commerce_civicrm_user_login($account);
    commerce_civicrm_user_update($account);
    $this->assertSame(['contact_sync.writeAccountEmail', 'contact_sync.writeAccountEmail', 'contact_sync.onAccountUpdate'], $this->called());
  }

  /**
   * This module's user hooks run after the civicrm module's.
   */
  public function testModuleImplementsAlter(): void {
    $implementations = ['commerce_civicrm' => FALSE, 'civicrm' => FALSE, 'user' => FALSE];
    commerce_civicrm_module_implements_alter($implementations, 'user_login');
    $this->assertSame(['civicrm', 'user', 'commerce_civicrm'], array_keys($implementations));

    $implementations = ['commerce_civicrm' => FALSE, 'civicrm' => FALSE];
    commerce_civicrm_module_implements_alter($implementations, 'user_update');
    $this->assertSame(['commerce_civicrm', 'civicrm'], array_keys($implementations));
    $implementations = ['civicrm' => FALSE];
    commerce_civicrm_module_implements_alter($implementations, 'user_insert');
    $this->assertSame(['civicrm'], array_keys($implementations));
  }

  /**
   * The account e-mail constraint on the user entity's mail field.
   */
  public function testEntityBaseFieldInfoAlter(): void {
    $mail = $this->createMock(BaseFieldDefinition::class);
    $mail->expects($this->once())->method('addConstraint')->with('CommerceCivicrmAccountEmail');
    $user_type = $this->createMock(EntityTypeInterface::class);
    $user_type->method('id')->willReturn('user');
    $fields = ['mail' => $mail];
    commerce_civicrm_entity_base_field_info_alter($fields, $user_type);

    $profile_type = $this->createMock(EntityTypeInterface::class);
    $profile_type->method('id')->willReturn('profile');
    commerce_civicrm_entity_base_field_info_alter($fields, $profile_type);
    $no_mail = [];
    commerce_civicrm_entity_base_field_info_alter($no_mail, $user_type);
    $this->assertSame([], $no_mail);
  }

  /**
   * A deleted customer profile archives its CiviCRM Addresses.
   */
  public function testProfileDelete(): void {
    $customer = $this->createMock(ProfileInterface::class);
    $customer->method('bundle')->willReturn('customer');
    $other = $this->createMock(ProfileInterface::class);
    $other->method('bundle')->willReturn('shipping');
    commerce_civicrm_profile_delete($customer);
    $this->contactSync();
    commerce_civicrm_profile_delete($other);
    commerce_civicrm_profile_delete($customer);
    $this->assertSame([['commerce_civicrm.contact_sync', 'onProfileDelete', [$customer]]], $this->calls);
  }

  /**
   * A form state of an entity form.
   */
  protected function entityFormState(?object $entity, string $operation = 'default'): FormState {
    $form_object = $this->createMock(EntityFormInterface::class);
    $form_object->method('getOperation')->willReturn($operation);
    $form_object->method('getEntity')->willReturn($entity);
    return (new FormState())->setFormObject($form_object);
  }

  /**
   * The address-book edit form writes the profile after its save.
   */
  public function testAddressBookEditForm(): void {
    $profile = $this->createMock(ProfileInterface::class);
    $profile->method('getEntityTypeId')->willReturn('profile');
    $profile->method('bundle')->willReturn('customer');
    $form = ['actions' => ['submit' => ['#submit' => ['::submitForm']]]];

    commerce_civicrm_form_alter($form, $this->entityFormState($profile, 'address-book-edit'), 'profile_customer_address_book_edit_form');
    $this->assertSame(['::submitForm', 'commerce_civicrm_address_book_edit_submit'], $form['actions']['submit']['#submit']);

    // Other forms are left alone.
    $other_form = ['actions' => ['submit' => ['#submit' => []]]];
    $not_entity = (new FormState())->setFormObject($this->createMock(FormInterface::class));
    commerce_civicrm_form_alter($other_form, $not_entity, 'x');
    commerce_civicrm_form_alter($other_form, $this->entityFormState($profile, 'edit'), 'x');
    $shipping = $this->createMock(ProfileInterface::class);
    $shipping->method('getEntityTypeId')->willReturn('profile');
    $shipping->method('bundle')->willReturn('shipping');
    commerce_civicrm_form_alter($other_form, $this->entityFormState($shipping, 'address-book-edit'), 'x');
    $user = $this->createMock(UserInterface::class);
    $user->method('getEntityTypeId')->willReturn('user');
    commerce_civicrm_form_alter($other_form, $this->entityFormState($user, 'address-book-edit'), 'x');
    $no_submit = [];
    commerce_civicrm_form_alter($no_submit, $this->entityFormState($profile, 'address-book-edit'), 'x');
    $this->assertSame(['actions' => ['submit' => ['#submit' => []]]], $other_form);
    $this->assertSame([], $no_submit);

    // The submit handler.
    commerce_civicrm_address_book_edit_submit($form, $this->entityFormState($profile));
    $this->contactSync();
    commerce_civicrm_address_book_edit_submit($form, $this->entityFormState($user));
    commerce_civicrm_address_book_edit_submit($form, $this->entityFormState($profile));
    $this->assertSame([['commerce_civicrm.contact_sync', 'writeAddressBookEdit', [$profile]]], $this->calls);
  }

  /**
   * Puts what a login attempt reaches in place.
   *
   * @param array $returns
   *   What the account provisioning returns, by method.
   * @param bool $flood_allowed
   *   Whether the flood control lets the request through.
   * @param string|array|null $destination
   *   The destination query parameter.
   */
  protected function loginServices(array $returns = [], bool $flood_allowed = TRUE, string|array|null $destination = NULL): void {
    $this->service(AccountProvisioning::class, 'commerce_civicrm.account_provisioning', ['accountExists', 'crmKnows', 'createAccount', 'takeReturn'], $returns + [
      'accountExists' => FALSE,
      'crmKnows' => '',
    ]);
    $this->container->set('config.factory', $this->getConfigFactoryStub(['user.flood' => ['ip_limit' => 50, 'ip_window' => 3600]]));
    $flood = $this->createMock(UserFloodControlInterface::class);
    $flood->method('isAllowed')->willReturnCallback(function (string $event, $limit, $window) use ($flood_allowed): bool {
      $this->calls[] = ['user.flood_control', 'isAllowed', [$event, $limit, $window]];
      return $flood_allowed;
    });
    $this->container->set('user.flood_control', $flood);
    $request_stack = new RequestStack();
    $request_stack->push(new Request($destination === NULL ? [] : ['destination' => $destination], [], [], [], [], ['REQUEST_URI' => '/checkout/12/login']));
    $this->container->set('request_stack', $request_stack);
    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')->willReturnCallback(static fn (string $route): string => match ($route) {
      'user.login' => '/user/login',
      'user.pass' => '/user/password',
    });
    $this->container->set('url_generator', $url_generator);
    $path_validator = $this->createMock(PathValidatorInterface::class);
    $path_validator->method('getUrlIfValidWithoutAccessCheck')->willReturn(FALSE);
    $this->container->set('path.validator', $path_validator);
  }

  /**
   * The errors of a form state, as strings.
   */
  protected static function errors(FormState $form_state): array {
    return array_map('strval', $form_state->getErrors());
  }

  /**
   * The login form: an account made for a person CiviCRM knows.
   */
  public function testLoginForm(): void {
    $account = $this->createMock(UserInterface::class);
    $this->loginServices(['crmKnows' => AccountProvisioning::KNOWN_CONTACT, 'createAccount' => $account], TRUE, '/checkout/12/login');
    $form = ['name' => ['#parents' => ['name']], '#validate' => ['::validateName', '::validateFinal']];
    $form_state = new FormState();
    commerce_civicrm_form_user_login_form_alter($form, $form_state, 'user_login_form');
    $this->assertSame(['commerce_civicrm_user_login_form_validate', '::validateName', '::validateFinal', 'commerce_civicrm_user_login_form_hint'], $form['#validate']);

    $form_state->setValue('name', ' anna@example.com ');
    commerce_civicrm_user_login_form_validate($form, $form_state);

    $this->assertSame(['name' => 'We have made your webshop account from our customer records and sent a one-time login link to <em class="placeholder">anna@example.com</em>. Use it to set your password.'], self::errors($form_state));
    $this->assertSame(['account_provisioning.accountExists', 'flood_control.isAllowed', 'account_provisioning.crmKnows', 'account_provisioning.createAccount'], $this->called());
    $this->assertSame(['user.failed_login_ip', 50, 3600], $this->calls[1][2]);
    $this->assertSame(['anna@example.com', '/checkout/12/login'], $this->calls[3][2]);
    $this->assertSame([['_user_mail_notify', ['password_reset', $account]]], FakeCivicrm::$functionCalls);

    // The message of the attempt itself gets no hint.
    commerce_civicrm_user_login_form_hint($form, $form_state);
    $this->assertStringNotContainsString('If you have not logged in', self::errors($form_state)['name']);
  }

  /**
   * The login form: what the login attempt leaves alone or refuses.
   */
  #[DataProvider('loginAttemptProvider')]
  public function testLoginAttempt(string $typed, array $returns, bool $flood_allowed, array $errors, int $mails): void {
    $this->loginServices($returns, $flood_allowed);
    $form = ['name' => ['#parents' => ['name']], '#validate' => []];
    $form_state = (new FormState())->setValue('name', $typed);
    commerce_civicrm_user_login_form_validate($form, $form_state);
    $this->assertSame($errors, self::errors($form_state));
    $this->assertCount($mails, FakeCivicrm::$functionCalls);
  }

  public static function loginAttemptProvider(): array {
    $other = 'This e-mail address belongs to an existing customer account with another e-mail address. Log in with that one, or contact customer support.';
    return [
      'a username' => ['anna', ['crmKnows' => AccountProvisioning::KNOWN_CONTACT], TRUE, [], 0],
      'an e-mail an account has' => ['anna@example.com', ['accountExists' => TRUE, 'crmKnows' => AccountProvisioning::KNOWN_CONTACT], TRUE, [], 0],
      'held back by the flood control' => ['anna@example.com', ['crmKnows' => AccountProvisioning::KNOWN_CONTACT], FALSE, [], 0],
      'CiviCRM knows it only on contacts with an account' => ['anna@example.com', ['crmKnows' => AccountProvisioning::KNOWN_ACCOUNT], TRUE, ['name' => $other], 0],
      'CiviCRM does not know it' => ['anna@example.com', [], TRUE, [], 0],
      'the account not made' => ['anna@example.com', ['crmKnows' => AccountProvisioning::KNOWN_CONTACT, 'createAccount' => NULL], TRUE, [], 0],
    ];
  }

  /**
   * The login form: every failed-login message gets the e-mail hint.
   */
  public function testLoginHint(): void {
    $this->loginServices();
    $form = ['name' => ['#parents' => ['name']]];
    $form_state = new FormState();
    $form_state->setErrorByName('pass', 'Wrong password.');
    $form_state->setErrorByName('name', 'Unrecognized username or password.');
    commerce_civicrm_user_login_form_hint($form, $form_state);
    $this->assertSame([
      'pass' => 'Wrong password.',
      'name' => 'Unrecognized username or password. If you have not logged in here before, log in with your e-mail address.',
    ], self::errors($form_state));

    // No error at the element; an element without parents.
    $clean = new FormState();
    commerce_civicrm_user_login_form_hint($form, $clean);
    $no_parents = ['name' => []];
    $with_error = new FormState();
    $with_error->setErrorByName('name', 'Unrecognized.');
    commerce_civicrm_user_login_form_hint($no_parents, $with_error);
    $this->assertSame([], self::errors($clean));
    $this->assertSame(['name' => 'Unrecognized.'], self::errors($with_error));
  }

  /**
   * The password-reset form: an account made, the link left to Drupal.
   */
  public function testPasswordResetForm(): void {
    $this->loginServices(['crmKnows' => AccountProvisioning::KNOWN_CONTACT, 'createAccount' => $this->createMock(UserInterface::class)], TRUE, '/oauth/authorize');
    $form = ['name' => ['#parents' => ['name']], '#validate' => ['::validateForm']];
    $form_state = new FormState();
    commerce_civicrm_form_user_pass_alter($form, $form_state, 'user_pass');
    $this->assertSame(['commerce_civicrm_user_pass_validate', '::validateForm'], $form['#validate']);

    $form_state->setValue('name', 'anna@example.com');
    commerce_civicrm_user_pass_validate($form, $form_state);
    $this->assertSame([], self::errors($form_state));
    $this->assertSame([], FakeCivicrm::$functionCalls);
    $this->assertSame(['user.password_request_ip', 50, 3600], $this->calls[1][2]);
    $this->assertSame(['anna@example.com', '/oauth/authorize'], $this->calls[3][2]);
  }

  /**
   * The registration form refuses an e-mail CiviCRM holds live.
   */
  public function testRegistrationForm(): void {
    $this->loginServices(['crmKnows' => static fn (string $email): string => match ($email) {
      'anna@example.com' => AccountProvisioning::KNOWN_CONTACT,
      'eva@example.com' => AccountProvisioning::KNOWN_ACCOUNT,
      default => '',
    }, 'accountExists' => static fn (string $email): bool => $email === 'taken@example.com']);
    $current_user = $this->createMock(AccountInterface::class);
    $current_user->method('hasPermission')->with('administer users')->willReturn(FALSE);
    $this->container->set('current_user', $current_user);

    $form = ['account' => ['mail' => ['#parents' => ['mail']]], '#validate' => ['::validateForm']];
    commerce_civicrm_form_user_register_form_alter($form, new FormState(), 'user_register_form');
    $this->assertSame(['::validateForm', 'commerce_civicrm_user_register_form_validate'], $form['#validate']);

    $errors = [];
    foreach (['anna@example.com', 'eva@example.com', 'ida@example.com', 'taken@example.com', ' '] as $email) {
      $form_state = (new FormState())->setValue('mail', $email);
      commerce_civicrm_user_register_form_validate($form, $form_state);
      $errors[$email] = self::errors($form_state)['mail'] ?? NULL;
    }
    $this->assertSame([
      'anna@example.com' => '<em class="placeholder">anna@example.com</em> is already in our customer records. <a href="/user/login">Log in</a> with it, or <a href="/user/password">reset your password</a>, to get your webshop account.',
      'eva@example.com' => 'This e-mail address belongs to an existing customer account with another e-mail address. Log in with that one, or contact customer support.',
      'ida@example.com' => NULL,
      'taken@example.com' => NULL,
      ' ' => NULL,
    ], $errors);
    // Checked against accounts by e-mail only.
    $this->assertSame([TRUE], array_values(array_unique(array_map(static fn (array $call) => $call[2][1] ?? NULL, array_filter($this->calls, static fn (array $call): bool => $call[1] === 'accountExists')))));

    // A form without the mail element.
    $no_mail = ['account' => []];
    $form_state = (new FormState())->setValue('mail', 'anna@example.com');
    commerce_civicrm_user_register_form_validate($no_mail, $form_state);
    $this->assertSame([], self::errors($form_state));
  }

  /**
   * Staff creating an account, and a site without the service: no check.
   */
  public function testRegistrationFormNotChecked(): void {
    $form = ['#validate' => []];
    commerce_civicrm_form_user_register_form_alter($form, new FormState(), 'user_register_form');
    $this->loginServices();
    $admin = $this->createMock(AccountInterface::class);
    $admin->method('hasPermission')->willReturn(TRUE);
    $this->container->set('current_user', $admin);
    commerce_civicrm_form_user_register_form_alter($form, new FormState(), 'user_register_form');
    $this->assertSame([], $form['#validate']);
  }

  /**
   * The checkout's login pane: login and registration.
   */
  public function testCheckoutLoginPane(): void {
    $this->loginServices(['crmKnows' => AccountProvisioning::KNOWN_ACCOUNT]);
    $form = [
      'login' => [
        'returning_customer' => ['name' => ['#parents' => ['login', 'returning_customer', 'name']]],
        'register' => ['mail' => ['#parents' => ['login', 'register', 'mail']]],
      ],
      '#validate' => ['::validateForm'],
    ];
    commerce_civicrm_form_commerce_checkout_flow_alter($form, new FormState(), 'commerce_checkout_flow_multistep_default');
    $this->assertSame(['commerce_civicrm_checkout_login_validate', '::validateForm', 'commerce_civicrm_checkout_login_hint'], $form['#validate']);

    // Login: a flagged message, which gets no hint.
    $login = (new FormState())->setTriggeringElement(['#op' => 'login'])->setValue(['login', 'returning_customer', 'name'], 'anna@example.com');
    commerce_civicrm_checkout_login_validate($form, $login);
    commerce_civicrm_checkout_login_hint($form, $login);
    $this->assertSame(['login][returning_customer][name' => 'This e-mail address belongs to an existing customer account with another e-mail address. Log in with that one, or contact customer support.'], self::errors($login));

    // Register.
    $register = (new FormState())->setTriggeringElement(['#op' => 'register'])->setValue(['login', 'register', 'mail'], 'eva@example.com');
    commerce_civicrm_checkout_login_validate($form, $register);
    $this->assertSame(['login][register][mail'], array_keys(self::errors($register)));

    // Another button; a form without the panes' elements.
    $other = (new FormState())->setTriggeringElement(['#op' => 'continue']);
    commerce_civicrm_checkout_login_validate($form, $other);
    commerce_civicrm_checkout_login_hint($form, $other);
    $bare = ['login' => []];
    commerce_civicrm_checkout_login_validate($bare, $login);
    commerce_civicrm_checkout_login_validate($bare, $register);
    commerce_civicrm_checkout_login_hint($bare, $login);
    $this->assertSame([], self::errors($other));
  }

  /**
   * The checkout's login: an account made goes on to the checkout.
   */
  public function testCheckoutLoginMakesAccount(): void {
    $this->loginServices(['crmKnows' => AccountProvisioning::KNOWN_CONTACT, 'createAccount' => $this->createMock(UserInterface::class)]);
    $form = ['login' => ['returning_customer' => ['name' => ['#parents' => ['name']]]]];
    $login = (new FormState())->setTriggeringElement(['#op' => 'login'])->setValue(['name'], 'anna@example.com');
    commerce_civicrm_checkout_login_validate($form, $login);
    $created = array_values(array_filter($this->calls, static fn (array $call): bool => $call[1] === 'createAccount'));
    $this->assertSame(['anna@example.com', '/checkout/12/login'], $created[0][2]);
  }

  /**
   * Forms the login, password and checkout alters leave alone.
   */
  public function testFormsLeftAlone(): void {
    $form = ['#validate' => []];
    // Without the service.
    commerce_civicrm_form_user_login_form_alter($form, new FormState(), 'user_login_form');
    commerce_civicrm_form_user_pass_alter($form, new FormState(), 'user_pass');
    commerce_civicrm_form_commerce_checkout_flow_alter($form, new FormState(), 'commerce_checkout_flow_multistep_default');
    commerce_civicrm_form_user_form_alter($form, new FormState(), 'user_form');
    // With it, but without their elements.
    $this->loginServices();
    commerce_civicrm_form_user_login_form_alter($form, new FormState(), 'user_login_form');
    commerce_civicrm_form_user_pass_alter($form, new FormState(), 'user_pass');
    commerce_civicrm_form_commerce_checkout_flow_alter($form, new FormState(), 'commerce_checkout_flow_multistep_default');
    commerce_civicrm_form_user_form_alter($form, new FormState(), 'user_form');
    $with_submit = ['actions' => ['submit' => ['#submit' => []]]];
    commerce_civicrm_form_user_form_alter($with_submit, new FormState(), 'user_form');
    $this->assertSame(['#validate' => []], $form);
    $this->assertSame([], $with_submit['actions']['submit']['#submit']);
  }

  /**
   * The account form: after the password is set, the person goes on.
   */
  public function testUserFormReturn(): void {
    $this->loginServices(['takeReturn' => static fn (UserInterface $account): ?string => $account->id() === 7 ? '/checkout/12/login' : NULL]);
    $form = ['actions' => ['submit' => ['#submit' => ['::submitForm']]]];
    $form_state = (new FormState())->set('user_pass_reset', TRUE);
    commerce_civicrm_form_user_form_alter($form, $form_state, 'user_form');
    $this->assertSame(['::submitForm', 'commerce_civicrm_user_form_return_submit'], $form['actions']['submit']['#submit']);

    $account = $this->createMock(UserInterface::class);
    $account->method('id')->willReturn(7);
    $with_password = $this->entityFormState($account)->setValue('pass', 'secret');
    commerce_civicrm_user_form_return_submit($form, $with_password);
    $this->assertInstanceOf(Url::class, $with_password->getRedirect());
    $this->assertSame('base:checkout/12/login', $with_password->getRedirect()->toUriString());

    // No return kept; no password set; not an account.
    $other = $this->createMock(UserInterface::class);
    $other->method('id')->willReturn(8);
    $no_return = $this->entityFormState($other)->setValue('pass', 'secret');
    commerce_civicrm_user_form_return_submit($form, $no_return);
    $no_password = $this->entityFormState($account)->setValue('pass', '');
    commerce_civicrm_user_form_return_submit($form, $no_password);
    $not_account = $this->entityFormState($this->createMock(ProfileInterface::class))->setValue('pass', 'secret');
    commerce_civicrm_user_form_return_submit($form, $not_account);
    $this->assertNull($no_return->getRedirect());
    $this->assertNull($no_password->getRedirect());
    $this->assertNull($not_account->getRedirect());
    $this->assertSame(['account_provisioning.takeReturn', 'account_provisioning.takeReturn'], array_values(array_filter($this->called(), static fn (string $call): bool => str_ends_with($call, 'takeReturn'))));
  }

}
