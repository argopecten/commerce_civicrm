<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\MembershipUpdater;
use Drupal\commerce_civicrm\Service\ProductFormHelper;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the CiviCRM settings on the product form.
 */
#[CoversClass(ProductFormHelper::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ProductFormHelperTest extends CivicrmUnitTestBase {

  /**
   * Builds the helper.
   */
  protected function buildHelper(?CivicrmHelper $civicrm_helper = NULL): ProductFormHelper {
    $membership_updater = $this->createMock(MembershipUpdater::class);
    $membership_updater->method('getMembershipTypes')->willReturn(['' => '- Select a membership type -', 'Print' => 'Print subscription']);
    if (!$civicrm_helper) {
      $civicrm_helper = $this->civicrmHelper();
      $civicrm_helper->method('isAvailable')->willReturn(TRUE);
    }
    $helper = new ProductFormHelper($this->loggerFactory(), $civicrm_helper, $membership_updater);
    $helper->setStringTranslation($this->getStringTranslationStub());
    return $helper;
  }

  /**
   * Builds a product with field_civicrm, holding the given value.
   *
   * @param string|null|false $value
   *   The field's value; NULL for an empty field, FALSE for no field.
   */
  protected function product(string|null|false $value, ?array &$set = NULL): ProductInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn($value === NULL);
    $field->method('__get')->with('value')->willReturn($value);
    $product = $this->createMock(ProductInterface::class);
    $product->method('hasField')->with('field_civicrm')->willReturn($value !== FALSE);
    $product->method('get')->with('field_civicrm')->willReturn($field);
    $product->method('set')->willReturnCallback(static function (string $name, $value) use (&$set, $product) {
      $set[$name] = $value;
      return $product;
    });
    return $product;
  }

  /**
   * Builds the state of a product form.
   */
  protected function formState(ProductInterface $product, array $values = []): FormStateInterface {
    $form_object = $this->createMock(EntityFormInterface::class);
    $form_object->method('getEntity')->willReturn($product);
    $form_state = $this->createMock(FormStateInterface::class);
    $form_state->method('getFormObject')->willReturn($form_object);
    $form_state->method('getValues')->willReturn($values);
    return $form_state;
  }

  /**
   * Programs CiviCRM's option lists.
   */
  protected function optionLists(): void {
    FakeCivicrm::on('FinancialType', 'get', [['id' => 1, 'name' => 'Donation', 'label' => 'Donation (label)']]);
    FakeCivicrm::on('Event', 'get', [['id' => 3, 'title' => 'Reader meeting', 'start_date' => '2026-11-01']]);
    FakeCivicrm::on('OptionValue', 'get', [['value' => '1', 'label' => 'Attendee']]);
    FakeCivicrm::on('Group', 'get', [['id' => 8, 'name' => 'newsletter', 'title' => 'Newsletter']]);
  }

  /**
   * @legacy-covers ::alterProductForm
   * @legacy-covers ::getProductSettings
   */
  public function testAlterProductForm(): void {
    $this->optionLists();
    $settings = ['enabled' => TRUE, 'entity' => 'event', 'event_id' => 3, 'participant_role_id' => 1, 'mailing_preferences' => ['double_opt_in' => 'double_opt_in']];
    $form = ['actions' => ['submit' => ['#submit' => ['::submitForm', '::save']]]];

    $this->buildHelper()->alterProductForm($form, $this->formState($this->product(json_encode($settings))), 'commerce_product_default_edit_form');

    $civicrm = $form['civicrm'];
    $this->assertSame('details', $civicrm['#type']);
    $this->assertTrue($civicrm['#open']);
    $this->assertTrue($civicrm['enabled']['#default_value']);
    $this->assertSame('event', $civicrm['entity']['#default_value']);
    $this->assertSame(['contribution', 'membership', 'event', 'mailing'], array_keys($civicrm['entity']['#options']));
    $this->assertSame(['' => '- Select a membership type -', 'Print' => 'Print subscription'], $civicrm['membership_type']['#options']);
    $this->assertNull($civicrm['membership_type']['#default_value']);
    $this->assertSame(['Donation' => 'Donation (label)'], $civicrm['contribution_type']['#options']);
    $this->assertSame(['', 3], array_keys($civicrm['event_id']['#options']));
    $this->assertSame(3, $civicrm['event_id']['#default_value']);
    $this->assertSame('Attendee', $civicrm['participant_role_id']['#options'][1]);
    $this->assertSame(1, $civicrm['participant_role_id']['#default_value']);
    $this->assertSame('Newsletter', $civicrm['mailing_group_id']['#options']['newsletter']);
    $this->assertSame(['double_opt_in' => 'double_opt_in'], $civicrm['mailing_preferences']['#default_value']);
    $this->assertSame(['value' => 'mailing'], $civicrm['mailing_preferences']['#states']['visible'][':input[name="civicrm[entity]"]']);
    $this->assertSame(['commerce_civicrm_product_form_submit', '::submitForm', '::save'], $form['actions']['submit']['#submit']);
  }

  /**
   * @legacy-covers ::alterProductForm
   */
  public function testAlterProductFormWithoutSubmitButton(): void {
    $this->optionLists();
    $form = [];
    $this->buildHelper()->alterProductForm($form, $this->formState($this->product(NULL)), 'commerce_product_default_add_form');
    $this->assertFalse($form['civicrm']['#open']);
    $this->assertFalse($form['civicrm']['enabled']['#default_value']);
    $this->assertSame('contribution', $form['civicrm']['entity']['#default_value']);
    $this->assertArrayNotHasKey('actions', $form);
  }

  /**
   * @legacy-covers ::alterProductForm
   */
  public function testAlterProductFormLeftAlone(): void {
    $form = ['title' => []];
    $this->buildHelper()->alterProductForm($form, $this->formState($this->product(FALSE)), 'commerce_product_default_edit_form');

    $unavailable = $this->createMock(CivicrmHelper::class);
    $unavailable->method('isAvailable')->willReturn(FALSE);
    $this->buildHelper($unavailable)->alterProductForm($form, $this->formState($this->product(NULL)), 'commerce_product_default_edit_form');

    $failing = $this->createMock(CivicrmHelper::class);
    $failing->method('isAvailable')->willThrowException(new \CRM_Core_Exception('broken'));
    $this->buildHelper($failing)->alterProductForm($form, $this->formState($this->product(NULL)), 'commerce_product_default_edit_form');

    $this->assertSame(['title' => []], $form);
    $this->assertSame(['CiviCRM helper service failed: broken'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::submitProductForm
   */
  #[DataProvider('submitProvider')]
  public function testSubmitProductForm(array $civicrm, array $expected): void {
    $set = [];
    $form = [];
    $this->buildHelper()->submitProductForm($form, $this->formState($this->product(NULL, $set), ['civicrm' => $civicrm]));
    $this->assertSame(['field_civicrm' => json_encode($expected)], $set);
  }

  public static function submitProvider(): array {
    $all = [
      'membership_type' => 'Print',
      'contribution_type' => 'Donation',
      'event_id' => '3',
      'participant_role_id' => '1',
      'mailing_group_id' => 'newsletter',
      'mailing_preferences' => ['double_opt_in' => 'double_opt_in', 'send_welcome' => 0],
    ];
    return [
      'disabled: the entity only' => [
        ['enabled' => 0, 'entity' => 'membership'] + $all,
        ['enabled' => FALSE, 'entity' => 'membership'],
      ],
      'no entity chosen: contribution' => [
        ['enabled' => 0],
        ['enabled' => FALSE, 'entity' => 'contribution'],
      ],
      'membership: its type' => [
        ['enabled' => 1, 'entity' => 'membership'] + $all,
        ['enabled' => TRUE, 'entity' => 'membership', 'membership_type' => 'Print'],
      ],
      'contribution: its financial type' => [
        ['enabled' => 1, 'entity' => 'contribution'] + $all,
        ['enabled' => TRUE, 'entity' => 'contribution', 'financial_type' => 'Donation'],
      ],
      'event: the event and the role' => [
        ['enabled' => 1, 'entity' => 'event'] + $all,
        ['enabled' => TRUE, 'entity' => 'event', 'event_id' => '3', 'participant_role_id' => '1'],
      ],
      'mailing: the group and the preferences ticked' => [
        ['enabled' => 1, 'entity' => 'mailing'] + $all,
        ['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'newsletter', 'mailing_preferences' => ['double_opt_in' => 'double_opt_in']],
      ],
      'an entity of no kind: no reference' => [
        ['enabled' => 1, 'entity' => 'other'],
        ['enabled' => TRUE, 'entity' => 'other'],
      ],
    ];
  }

  /**
   * @legacy-covers ::submitProductForm
   */
  public function testSubmitProductFormWithoutField(): void {
    $set = [];
    $form = [];
    $this->buildHelper()->submitProductForm($form, $this->formState($this->product(FALSE, $set), ['civicrm' => ['enabled' => 1]]));
    $this->assertSame([], $set);
  }

  /**
   * @legacy-covers ::getProductSettings
   */
  public function testGetProductSettings(): void {
    $defaults = [
      'enabled' => FALSE,
      'entity' => 'contribution',
      'membership_type' => NULL,
      'financial_type' => NULL,
      'event_id' => NULL,
      'participant_role_id' => NULL,
      'group' => NULL,
      'mailing_preferences' => [],
    ];
    $helper = $this->buildHelper();
    $this->assertSame($defaults, $helper->getProductSettings($this->product(FALSE)));
    $this->assertSame($defaults, $helper->getProductSettings($this->product(NULL)));
    $this->assertSame($defaults, $helper->getProductSettings($this->product('not json')));
    $this->assertSame(['enabled' => TRUE, 'entity' => 'membership', 'membership_type' => 'Print'] + $defaults, $helper->getProductSettings($this->product('{"enabled":true,"entity":"membership","membership_type":"Print"}')));
  }

  /**
   * @legacy-covers ::getFinancialTypes
   */
  public function testGetFinancialTypes(): void {
    $this->optionLists();
    $helper = $this->buildHelper();
    $this->assertSame(['Donation' => 'Donation (label)'], $helper->getFinancialTypes());
    $call = FakeCivicrm::calls('FinancialType', 'get')[0];
    $this->assertSame([['is_active', '=', TRUE]], $call->where());
    $this->assertSame([[0]], $call->argumentsOf('setLimit'));

    FakeCivicrm::on('FinancialType', 'get', []);
    $this->assertSame(['' => 'No active financial types found'], array_map('strval', $helper->getFinancialTypes()));

    FakeCivicrm::on('FinancialType', 'get', new \CRM_Core_Exception('refused'));
    $this->assertSame(['' => 'Error loading financial types'], array_map('strval', $helper->getFinancialTypes()));
    $this->assertSame(['Failed to retrieve CiviCRM Financial Types: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::getEvents
   * @legacy-covers ::getParticipantRoles
   * @legacy-covers ::getMailingGroups
   */
  public function testOptionLists(): void {
    $this->optionLists();
    $helper = $this->buildHelper();
    $this->assertSame(['' => '- Select an event -', 3 => 'Reader meeting'], array_map('strval', $helper->getEvents()));
    $this->assertSame(['' => '- Select a participant role -', 1 => 'Attendee'], array_map('strval', $helper->getParticipantRoles()));
    $this->assertSame([['option_group_id:name', '=', 'participant_role'], ['is_active', '=', TRUE]], FakeCivicrm::calls('OptionValue', 'get')[0]->where());
    $this->assertSame(['' => '- Select a mailing group -', 'newsletter' => 'Newsletter'], array_map('strval', $helper->getMailingGroups()));
    $this->assertSame([['is_active', '=', TRUE], ['group_type:name', 'CONTAINS', 'Mailing List']], FakeCivicrm::calls('Group', 'get')[0]->where());
  }

  /**
   * @legacy-covers ::getFinancialTypes
   * @legacy-covers ::getEvents
   * @legacy-covers ::getParticipantRoles
   * @legacy-covers ::getMailingGroups
   */
  public function testOptionListsWithoutCivicrm(): void {
    $helper = $this->buildHelper($this->civicrmHelper(FALSE));
    foreach (['getFinancialTypes', 'getEvents', 'getParticipantRoles', 'getMailingGroups'] as $method) {
      $this->assertSame(['' => 'CiviCRM not available'], array_map('strval', $helper->$method()), $method);
    }
    $this->assertSame([], FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::getEvents
   * @legacy-covers ::getParticipantRoles
   * @legacy-covers ::getMailingGroups
   */
  public function testOptionListsOnError(): void {
    foreach (['Event', 'OptionValue', 'Group'] as $entity) {
      FakeCivicrm::on($entity, 'get', new \CRM_Core_Exception('refused'));
    }
    $helper = $this->buildHelper();
    $this->assertSame(['' => 'Error loading events'], array_map('strval', $helper->getEvents()));
    $this->assertSame(['' => 'Error loading participant roles'], array_map('strval', $helper->getParticipantRoles()));
    $this->assertSame(['' => 'Error loading mailing groups'], array_map('strval', $helper->getMailingGroups()));
    $this->assertSame([
      'Failed to retrieve CiviCRM Events: refused',
      'Failed to retrieve CiviCRM Participant Roles: refused',
      'Failed to retrieve CiviCRM Mailing Groups: refused',
    ], $this->logger->messages('error'));
  }

}
