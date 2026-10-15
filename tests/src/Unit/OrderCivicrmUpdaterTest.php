<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\ContributionParamsEvent;
use Drupal\commerce_civicrm\Event\MembershipDatesEvent;
use Drupal\commerce_civicrm\Event\OrderItemDirectivesEvent;
use Drupal\commerce_civicrm\Event\OrderProcessedEvent;
use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\ContactUpdater;
use Drupal\commerce_civicrm\Service\ContributionUpdater;
use Drupal\commerce_civicrm\Service\MailingUpdater;
use Drupal\commerce_civicrm\Service\MembershipUpdater;
use Drupal\commerce_civicrm\Service\OrderCivicrmUpdater;
use Drupal\commerce_civicrm\Service\ParticipantUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;
use Drupal\state_machine\Plugin\Workflow\WorkflowInterface;
use Drupal\state_machine\Plugin\Workflow\WorkflowState;
use Drupal\state_machine\Plugin\Workflow\WorkflowTransition;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeAction;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests the order pipeline: an order's contribution, line items and records.
 */
#[CoversClass(OrderCivicrmUpdater::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class OrderCivicrmUpdaterTest extends CivicrmUnitTestBase {

  /**
   * The request time: 2026-01-01 10:00 UTC.
   */
  const REQUEST_TIME = 1767261600;

  /**
   * The event dispatcher, with the events it dispatched.
   */
  protected EventDispatcher $dispatcher;

  /**
   * The events dispatched: [name, event].
   */
  protected array $events = [];

  /**
   * The calls of the mocked collaborators: [method, arguments].
   */
  protected array $collaborators = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $language_manager = $this->createMock(LanguageManagerInterface::class);
    $language_manager->method('getCurrentLanguage')->willReturn($language);
    $container = new ContainerBuilder();
    $container->set('language_manager', $language_manager);
    \Drupal::setContainer($container);

    $this->dispatcher = new EventDispatcher();
    foreach ([CommerceCivicrmEvents::ORDER_PROCESSED, CommerceCivicrmEvents::ORDER_CANCELLED, CommerceCivicrmEvents::CONTRIBUTION_PARAMS, CommerceCivicrmEvents::ORDER_ITEM_DIRECTIVES, CommerceCivicrmEvents::MEMBERSHIP_DATES] as $name) {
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
   * Builds the updater over mocked collaborators.
   *
   * @param array $state
   *   What the collaborators answer; see the defaults.
   */
  protected function buildUpdater(array $state = []): OrderCivicrmUpdater {
    $state += [
      'ready' => TRUE,
      'contact' => 5,
      'existing_contribution' => NULL,
      'payment' => NULL,
      'instrument' => NULL,
      'all_contributions' => [],
      'cancelled_contributions' => [],
      'membership_types' => ['Print' => 3, 'Online' => 4],
      'financial_types' => ['Member Dues' => 2, 'Donation' => 1, 'Event Fee' => 6],
      'groups' => ['newsletter' => 8, 'offers' => 11],
      'membership_type_details' => [
        3 => ['id' => 3, 'name' => 'Print', 'financial_type_id' => 2],
        4 => ['id' => 4, 'name' => 'Online', 'financial_type_id' => NULL],
      ],
      'existing_memberships' => [],
      'cancel_membership' => [],
      'cancel_participant' => [],
      'subscribe' => TRUE,
      'unsubscribe' => TRUE,
      'date_mode' => NULL,
      'order' => [],
    ];
    $state['order'] += [
      'paid_states' => ['completed', 'shipped', 'paid'],
      'cancel_transitions' => ['cancel'],
      'record_transitions' => [],
      'activity_type' => '',
    ];
    $record = function (string $method, array $arguments, mixed $return): mixed {
      $this->collaborators[] = [$method, $arguments];
      return $return;
    };
    $lookup = static fn (array $map) => static fn ($reference): ?int => $reference === NULL || $reference === '' ? NULL : (is_numeric($reference) ? (int) $reference : ($map[$reference] ?? NULL));

    $helper = $this->createMock(CivicrmHelper::class);
    $helper->method('isReadyForOperations')->willReturn($state['ready']);
    $helper->method('ensureCommerceOrderCustomFields')->willReturnCallback(static fn () => $record('ensureCommerceOrderCustomFields', [], TRUE));
    $helper->method('resolveMembershipTypeId')->willReturnCallback($lookup($state['membership_types']));
    $helper->method('resolveFinancialTypeId')->willReturnCallback($lookup($state['financial_types']));
    $helper->method('resolveGroupId')->willReturnCallback($lookup($state['groups']));

    $contacts = $this->createMock(ContactUpdater::class);
    $contacts->method('getContactIdByUser')->willReturn($state['contact']);

    $contributions = $this->createMock(ContributionUpdater::class);
    $contributions->method('findExistingContributionForOrder')->willReturnCallback(static fn () => $state['existing_contribution'] instanceof \Closure ? ($state['existing_contribution'])() : $state['existing_contribution']);
    $contributions->method('getLatestCompletedPayment')->willReturn($state['payment']);
    $contributions->method('getPaymentInstrumentId')->willReturn($state['instrument']);
    $contributions->method('findAllContributionsForOrder')->willReturn($state['all_contributions']);
    $contributions->method('cancelContributionsFromOrder')->willReturn($state['cancelled_contributions']);

    $memberships = $this->createMock(MembershipUpdater::class);
    $memberships->method('getMembershipTypeDetails')->willReturnCallback(static fn (int $id): ?array => $state['membership_type_details'][$id] ?? NULL);
    $memberships->method('findExistingMembership')->willReturnCallback(static fn (int $contact_id, int $type_id): ?array => $state['existing_memberships'][$type_id] ?? NULL);
    $memberships->method('cancelMembershipById')->willReturnCallback(static fn (int $id) => $record('cancelMembershipById', [$id], $state['cancel_membership'][$id] ?? TRUE));

    $mailings = $this->createMock(MailingUpdater::class);
    $mailings->method('processMailingSubscriptionFromOrder')->willReturnCallback(static fn (int $contact_id, int $group_id, OrderInterface $order, array $preferences) => $record('subscribe', [$contact_id, $group_id, $preferences], $state['subscribe']));
    $mailings->method('removeContactFromMailingGroup')->willReturnCallback(static fn (int $contact_id, int $group_id) => $record('unsubscribe', [$contact_id, $group_id], $state['unsubscribe']));

    $participants = $this->createMock(ParticipantUpdater::class);
    $participants->method('cancelParticipant')->willReturnCallback(static function (int $id) use ($record, $state) {
      $outcome = $state['cancel_participant'][$id] ?? TRUE;
      if ($outcome instanceof \Throwable) {
        throw $outcome;
      }
      return $record('cancelParticipant', [$id], $outcome);
    });

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(self::REQUEST_TIME);

    return new OrderCivicrmUpdater(
      $this->loggerFactory(),
      $helper,
      $contacts,
      $contributions,
      $memberships,
      $mailings,
      $participants,
      $this->dispatcher,
      $this->settings(['membership' => ['date_mode' => $state['date_mode']], 'order' => $state['order']]),
      $time,
    );
  }

  /**
   * Builds an order.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface[] $items
   *   The order items.
   * @param array $options
   *   'customer' (a UserInterface, NULL for none, 'anonymous'), 'completed'
   *   (the completed time), 'state', 'balance' (a Price or NULL). The state's
   *   workflow has the transitions place, paid and cancel.
   */
  protected function order(array $items = [], array $options = []): OrderInterface {
    $options += ['customer' => 'buyer', 'completed' => NULL, 'state' => 'completed', 'balance' => NULL];
    $workflow = $this->createMock(WorkflowInterface::class);
    $workflow->method('getTransitions')->willReturnCallback(static function (): array {
      $states = [];
      foreach (['draft', 'pending', 'paid', 'canceled'] as $id) {
        $states[$id] = new WorkflowState($id, $id);
      }
      return [
        'place' => new WorkflowTransition('place', 'Place', [$states['draft']], $states['pending']),
        'paid' => new WorkflowTransition('paid', 'Paid', [$states['pending']], $states['paid']),
        'cancel' => new WorkflowTransition('cancel', 'Cancel', [$states['draft'], $states['pending'], $states['paid']], $states['canceled']),
      ];
    });
    $customer = $options['customer'];
    if (is_string($customer)) {
      $customer = $this->createMock(UserInterface::class);
      $customer->method('isAnonymous')->willReturn($options['customer'] === 'anonymous');
      $customer->method('id')->willReturn($options['customer'] === 'anonymous' ? 0 : 7);
    }
    $state = $this->createMock(StateItemInterface::class);
    $state->method('getId')->willReturn($options['state']);
    $state->method('getWorkflow')->willReturn($workflow);

    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn('42');
    $order->method('getCustomer')->willReturn($customer);
    $order->method('getItems')->willReturn($items);
    $order->method('getCompletedTime')->willReturn($options['completed']);
    $order->method('getState')->willReturn($state);
    $order->method('getBalance')->willReturn($options['balance']);
    return $order;
  }

  /**
   * Builds an order item of a product with a field_civicrm value.
   *
   * @param array|string|null $settings
   *   The field's settings; a string for a raw value; NULL for a product
   *   without the field.
   * @param array $options
   *   'total' (NULL for none), 'unit' (NULL for none), 'quantity', 'title',
   *   'id', 'purchased' ('variation', 'not a variation', 'no product',
   *   'nothing').
   */
  protected function item(array|string|null $settings, array $options = []): OrderItemInterface {
    $options += ['total' => '10.00', 'unit' => '10.00', 'quantity' => '1', 'title' => 'Print subscription', 'id' => 61, 'purchased' => 'variation'];

    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn($settings === '');
    $field->method('__get')->with('value')->willReturn(is_array($settings) ? json_encode($settings) : $settings);
    $field->method('__isset')->with('value')->willReturn($settings !== NULL);
    $product = $this->createMock(ProductInterface::class);
    $product->method('hasField')->with('field_civicrm')->willReturn($settings !== NULL);
    $product->method('get')->with('field_civicrm')->willReturn($field);

    $purchased = match ($options['purchased']) {
      'variation', 'no product' => $this->createMock(ProductVariationInterface::class),
      'not a variation' => $this->createMock(PurchasableEntityInterface::class),
      'nothing' => NULL,
    };
    if ($purchased instanceof ProductVariationInterface) {
      $purchased->method('getProduct')->willReturn($options['purchased'] === 'variation' ? $product : NULL);
    }

    $item = $this->createMock(OrderItemInterface::class);
    $item->method('getPurchasedEntity')->willReturn($purchased);
    $item->method('getTotalPrice')->willReturn($options['total'] === NULL ? NULL : new Price($options['total'], 'HUF'));
    $item->method('getUnitPrice')->willReturn($options['unit'] === NULL ? NULL : new Price($options['unit'], 'HUF'));
    $item->method('getQuantity')->willReturn($options['quantity']);
    $item->method('getTitle')->willReturn($options['title']);
    $item->method('id')->willReturn($options['id']);
    return $item;
  }

  /**
   * Builds a payment.
   */
  protected function payment(?string $remote_id = 'trx-1', ?int $completed = 1767265200): PaymentInterface {
    $payment = $this->createMock(PaymentInterface::class);
    $payment->method('id')->willReturn('17');
    $payment->method('getRemoteId')->willReturn($remote_id);
    $payment->method('getCompletedTime')->willReturn($completed);
    return $payment;
  }

  /**
   * Programs the contribution Order::create makes and its line entities.
   *
   * @param array $lines
   *   The line items of contribution 300, each [entity_table, entity_id].
   */
  protected function civicrmOrder(array $lines = [], array $created = ['id' => 300]): void {
    FakeCivicrm::on('Order', 'create', [$created]);
    FakeCivicrm::on('LineItem', 'get', array_map(static fn (array $line): array => ['entity_table' => $line[0], 'entity_id' => $line[1]], $lines));
  }

  /**
   * The line items sent to Order::create.
   */
  protected function sentLines(): array {
    return array_map(static fn (array $arguments): array => $arguments[0], FakeCivicrm::calls('Order', 'create')[0]->argumentsOf('addLineItem'));
  }

  /**
   * The contribution values sent to Order::create.
   */
  protected function sentContribution(): array {
    return FakeCivicrm::calls('Order', 'create')[0]->argumentsOf('setContributionValues')[0][0];
  }

  /**
   * @legacy-covers ::processOrder
   * @legacy-covers ::resolveContactId
   * @legacy-covers ::buildOrderDirectives
   * @legacy-covers ::buildDefaultDirectives
   * @legacy-covers ::partitionDirectives
   * @legacy-covers ::createCiviOrder
   * @legacy-covers ::buildLineItem
   * @legacy-covers ::resolveMembershipDates
   * @legacy-covers ::isOrderPaid
   * @legacy-covers ::getContributionLineEntities
   * @legacy-covers ::reassertMembershipDates
   */
  public function testProcessOrder(): void {
    $today = (new \DateTimeImmutable())->format('Y-m-d');
    $payment = $this->payment();
    $order = $this->order([
      $this->item(['enabled' => TRUE, 'entity' => 'membership', 'membership_type' => 'Print', 'financial_type' => 'Member Dues'], ['total' => '12.00', 'unit' => '6.00', 'quantity' => '2.00']),
      $this->item(['enabled' => TRUE, 'entity' => 'contribution', 'financial_type' => 'Donation'], ['total' => '5.00', 'unit' => '5.00', 'title' => 'Donation', 'id' => 62]),
      $this->item(['enabled' => TRUE, 'entity' => 'event', 'event_id' => 3, 'participant_role_id' => 1, 'financial_type' => NULL], ['total' => '20.00', 'title' => 'Reader meeting', 'id' => 63]),
      $this->item(['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'newsletter', 'mailing_preferences' => ['double_opt_in' => 'double_opt_in']], ['total' => '0.00', 'title' => 'Newsletter', 'id' => 64]),
    ]);
    $this->civicrmOrder([['civicrm_membership', 9], ['civicrm_participant', 12], ['civicrm_contribution', 300], ['civicrm_membership', 9], ['', 5]]);

    $records = $this->buildUpdater(['payment' => $payment, 'instrument' => 13])->processOrder($order, ['transition' => 'paid']);

    $this->assertSame(['contributions' => [300], 'memberships' => [9], 'participants' => [12], 'mailings' => [8]], $records);
    $this->assertSame([
      'contact_id' => 5,
      'financial_type_id' => 2,
      'currency' => 'HUF',
      'receive_date' => date('Y-m-d H:i:s', 1767265200),
      'source' => 'Commerce Order #42',
      'Commerce_Order.commerce_order_id' => 42,
      'Commerce_Order.commerce_payment_id' => 17,
      'trxn_id' => 'trx-1',
      'payment_instrument_id' => 13,
    ], $this->sentContribution());
    $this->assertSame([
      [
        'membership_type_id' => 3,
        'financial_type_id' => 2,
        'label' => 'Print subscription',
        'qty' => 2,
        'unit_price' => '6.00',
        'line_total_inclusive' => '12.00',
        'entity_id.source' => 'Commerce Order #42',
        'entity_id.join_date' => $today,
        'entity_id.start_date' => $today,
      ],
      [
        'financial_type_id' => 1,
        'label' => 'Donation',
        'qty' => 1,
        'unit_price' => '5.00',
        'line_total_inclusive' => '5.00',
      ],
      [
        'entity_table' => 'civicrm_participant',
        'financial_type_id' => 6,
        'label' => 'Reader meeting',
        'qty' => 1,
        'unit_price' => '10.00',
        'line_total_inclusive' => '20.00',
        'entity_id.event_id' => 3,
        'entity_id.status_id:name' => 'Registered',
        'entity_id.source' => 'Commerce Order #42',
        'entity_id.role_id' => 1,
      ],
    ], $this->sentLines());
    $this->assertSame([
      'contribution_id' => 300,
      'total_amount' => '37.00',
      'trxn_date' => date('Y-m-d H:i:s', 1767265200),
      'trxn_id' => 'trx-1',
      'payment_instrument_id' => 13,
    ], FakeCivicrm::calls('Payment', 'create')[0]->values());
    $this->assertSame(['ensureCommerceOrderCustomFields', 'subscribe'], array_column($this->collaborators, 0));
    $this->assertSame([5, 8, ['double_opt_in' => 'double_opt_in']], $this->collaborators[1][1]);

    $processed = $this->eventsOf(CommerceCivicrmEvents::ORDER_PROCESSED);
    $this->assertCount(1, $processed);
    $this->assertSame(['transition' => 'paid', 'phase' => 'create'], $processed[0]->getContext());
    $this->assertSame($records, $processed[0]->getRecords());
    $this->assertSame(5, $processed[0]->getContactId());
    $this->assertCount(4, $this->eventsOf(CommerceCivicrmEvents::ORDER_ITEM_DIRECTIVES));
    $this->assertSame([], $this->eventsOf(CommerceCivicrmEvents::MEMBERSHIP_DATES));
  }

  /**
   * @legacy-covers ::processOrder
   */
  public function testProcessOrderMailingOnly(): void {
    $order = $this->order([
      $this->item(['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'newsletter']),
      $this->item(['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'nowhere']),
    ]);
    $this->assertSame(['mailings' => [8]], $this->buildUpdater()->processOrder($order));
    $this->assertSame([], FakeCivicrm::$actions);
    $this->assertSame([5, 8, []], $this->collaborators[1][1]);

    $this->collaborators = [];
    $this->assertSame([], $this->buildUpdater(['subscribe' => FALSE])->processOrder($order));
    $this->assertSame(['Completed processing order 42. Created records: []'], array_slice($this->logger->messages('info'), -1));
  }

  /**
   * @legacy-covers ::processOrder
   * @legacy-covers ::resolveContactId
   */
  #[DataProvider('processOrderSkippedProvider')]
  public function testProcessOrderSkipped(array $state, array $order_options, bool $with_items, array $expected, string $level, string $message): void {
    $items = $with_items ? [$this->item(['enabled' => TRUE, 'entity' => 'contribution', 'financial_type' => 'Donation'])] : [$this->item(['enabled' => FALSE])];
    $this->assertSame($expected, $this->buildUpdater($state)->processOrder($this->order($items, $order_options)));
    $this->assertSame($message, $this->logger->messages($level)[0] ?? NULL);
    $this->assertSame([], FakeCivicrm::$actions);
    $this->assertSame([], $this->eventsOf(CommerceCivicrmEvents::ORDER_PROCESSED));
  }

  public static function processOrderSkippedProvider(): array {
    return [
      'CiviCRM not ready' => [
        ['ready' => FALSE], [], TRUE, [],
        'error', 'CiviCRM is not available - skipping order 42 processing',
      ],
      'no customer' => [
        [], ['customer' => NULL], TRUE, [],
        'warning', 'Could not resolve a CiviCRM contact for order 42 (customer none)',
      ],
      'an anonymous customer' => [
        [], ['customer' => 'anonymous'], TRUE, [],
        'warning', 'Could not resolve a CiviCRM contact for order 42 (customer 0)',
      ],
      'a customer without a contact' => [
        ['contact' => NULL], [], TRUE, [],
        'warning', 'Could not resolve a CiviCRM contact for order 42 (customer 7)',
      ],
      'the contribution made already' => [
        ['existing_contribution' => 300], [], TRUE, ['contributions' => [300]],
        'info', 'Contribution already exists for order 42: 300 - skipping',
      ],
      'no CiviCRM item' => [
        [], [], FALSE, [],
        'info', 'Order 42 has no CiviCRM-enabled items - nothing to do',
      ],
    ];
  }

  /**
   * @legacy-covers ::buildOrderDirectives
   * @legacy-covers ::buildDefaultDirectives
   */
  public function testBuildOrderDirectives(): void {
    $items = [
      $this->item(NULL),
      $this->item('', ['id' => 2]),
      $this->item(['enabled' => TRUE, 'entity' => 'membership'], ['purchased' => 'nothing']),
      $this->item(['enabled' => TRUE, 'entity' => 'membership'], ['purchased' => 'not a variation']),
      $this->item(['enabled' => TRUE, 'entity' => 'membership'], ['purchased' => 'no product']),
      $this->item(['enabled' => TRUE, 'entity' => 'membership'], ['total' => NULL]),
      $this->item(['enabled' => TRUE, 'entity' => 'shipping']),
      $this->item(['enabled' => TRUE, 'entity' => 'membership', 'membership_type' => 'Online'], ['unit' => NULL, 'id' => 70]),
    ];
    // A subscriber turns the last item's directive into two.
    $this->dispatcher->addListener(CommerceCivicrmEvents::ORDER_ITEM_DIRECTIVES, static function (OrderItemDirectivesEvent $event): void {
      if ($event->getDirectives()) {
        $event->setDirectives([...$event->getDirectives(), ['type' => 'mailing', 'group' => 'offers']]);
      }
    });

    $directives = $this->buildUpdater()->buildOrderDirectives($this->order($items), 5, ['phase' => 'create']);
    $this->assertSame([
      [
        'type' => 'membership',
        'amount' => '10.00',
        'currency' => 'HUF',
        'quantity' => 1,
        'unit_price' => '10.00',
        'label' => 'Print subscription',
        'order_item_id' => 70,
        'membership_type' => 'Online',
        'financial_type' => NULL,
      ],
      ['type' => 'mailing', 'group' => 'offers'],
    ], $directives);
    $this->assertCount(8, $this->eventsOf(CommerceCivicrmEvents::ORDER_ITEM_DIRECTIVES));
    $this->assertSame(['phase' => 'create'], $this->eventsOf(CommerceCivicrmEvents::ORDER_ITEM_DIRECTIVES)[0]->getContext());
  }

  /**
   * @legacy-covers ::getCivicrmProductSettings
   */
  public function testGetCivicrmProductSettings(): void {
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
    $updater = $this->buildUpdater();
    $product = fn (array|string|null $settings): ProductInterface => $this->item($settings)->getPurchasedEntity()->getProduct();

    $this->assertSame($defaults, $updater->getCivicrmProductSettings($product(NULL)));
    $this->assertSame($defaults, $updater->getCivicrmProductSettings($product('')));
    $this->assertSame($defaults, $updater->getCivicrmProductSettings($product('{broken')));
    $this->assertSame(array_merge($defaults, ['enabled' => TRUE, 'entity' => 'event', 'event_id' => 3]), $updater->getCivicrmProductSettings($product(['enabled' => TRUE, 'entity' => 'event', 'event_id' => 3])));
  }

  /**
   * @legacy-covers ::createCiviOrder
   * @legacy-covers ::scaleDirectiveAmounts
   * @legacy-covers ::buildLineItem
   * @legacy-covers ::isOrderPaid
   */
  public function testCreateCiviOrderRenewal(): void {
    $this->civicrmOrder([['civicrm_membership', 9]], ['contribution_id' => 310]);
    $directives = [
      ['type' => 'membership', 'membership_type' => 'Print', 'amount' => '10.00', 'quantity' => 1, 'currency' => 'EUR'],
      ['type' => 'contribution', 'financial_type' => 'Donation', 'amount' => '30.00', 'quantity' => 3, 'label' => 'Gift'],
    ];
    $order = $this->order([], ['state' => 'draft', 'balance' => new Price('0', 'EUR')]);

    $records = $this->buildUpdater(['existing_memberships' => [3 => ['id' => '9']]])->createCiviOrder($order, 5, $directives, $this->payment(NULL, NULL), ['phase' => 'renewal'], '20.00');

    $this->assertSame(['contributions' => [310], 'memberships' => [9]], $records);
    $this->assertSame([
      [
        'membership_type_id' => 3,
        'financial_type_id' => 2,
        'label' => 'Print',
        'qty' => 1,
        'unit_price' => '5.00',
        'line_total_inclusive' => '5.00',
        'entity_id.source' => 'Commerce Order #42 (Renewal)',
        'entity_id' => 9,
      ],
      [
        'financial_type_id' => 1,
        'label' => 'Gift',
        'qty' => 3,
        'unit_price' => '5.00',
        'line_total_inclusive' => '15.00',
      ],
    ], $this->sentLines());
    $contribution = $this->sentContribution();
    $this->assertSame('Commerce Order #42 (Renewal)', $contribution['source']);
    $this->assertSame('EUR', $contribution['currency']);
    $this->assertSame(date('Y-m-d H:i:s', self::REQUEST_TIME), $contribution['receive_date']);
    $this->assertSame(17, $contribution['Commerce_Order.commerce_payment_id']);
    $this->assertArrayNotHasKey('trxn_id', $contribution);
    $this->assertArrayNotHasKey('payment_instrument_id', $contribution);
    // A zero balance is paid: the payment is recorded, without a trxn_id.
    $this->assertSame(['contribution_id' => 310, 'total_amount' => '20.00', 'trxn_date' => date('Y-m-d H:i:s', self::REQUEST_TIME)], FakeCivicrm::calls('Payment', 'create')[0]->values());
  }

  /**
   * @legacy-covers ::createCiviOrder
   * @legacy-covers ::isOrderPaid
   */
  #[DataProvider('paidProvider')]
  public function testCreateCiviOrderPayment(string $state, ?string $balance, bool $paid): void {
    $this->civicrmOrder();
    $order = $this->order([], ['state' => $state, 'balance' => $balance === NULL ? NULL : new Price($balance, 'HUF'), 'completed' => 1767268800]);
    $records = $this->buildUpdater()->createCiviOrder($order, 5, [['type' => 'contribution', 'financial_type' => 'Donation', 'amount' => '5.00']], NULL);

    $this->assertSame(['contributions' => [300]], $records);
    $this->assertCount($paid ? 1 : 0, FakeCivicrm::calls('Payment', 'create'));
    $contribution = $this->sentContribution();
    $this->assertSame('EUR', $contribution['currency']);
    $this->assertSame(date('Y-m-d H:i:s', 1767268800), $contribution['receive_date']);
    $this->assertArrayNotHasKey('Commerce_Order.commerce_payment_id', $contribution);
  }

  public static function paidProvider(): array {
    return [
      'completed' => ['completed', '5.00', TRUE],
      'shipped' => ['shipped', '5.00', TRUE],
      'paid' => ['paid', '5.00', TRUE],
      'a balance of zero' => ['validation', '0', TRUE],
      'a negative balance' => ['validation', '-1.00', TRUE],
      'a balance to pay' => ['validation', '5.00', FALSE],
      'no balance' => ['draft', NULL, FALSE],
    ];
  }

  /**
   * @legacy-covers ::createCiviOrder
   */
  public function testCreateCiviOrderParamsAltered(): void {
    $this->civicrmOrder();
    $this->dispatcher->addListener(CommerceCivicrmEvents::CONTRIBUTION_PARAMS, static function (ContributionParamsEvent $event): void {
      $event->setContributionValues(['source' => 'Altered'] + $event->getContributionValues());
      $event->setLineItems([['financial_type_id' => 9, 'line_total' => '1.00']]);
    });
    $this->buildUpdater(['instrument' => 13])->createCiviOrder($this->order(), 5, [['type' => 'contribution', 'financial_type' => 'Donation', 'amount' => '5.00']], $this->payment());

    $this->assertSame('Altered', $this->sentContribution()['source']);
    $this->assertSame([['financial_type_id' => 9, 'line_total' => '1.00']], $this->sentLines());
    $event = $this->eventsOf(CommerceCivicrmEvents::CONTRIBUTION_PARAMS)[0];
    $this->assertSame([], $event->getContext());
    $this->assertNotNull($event->getPayment());
  }

  /**
   * @legacy-covers ::createCiviOrder
   */
  public function testCreateCiviOrderNoContribution(): void {
    $directive = [['type' => 'contribution', 'financial_type' => 'Donation', 'amount' => '5.00']];
    $updater = $this->buildUpdater();

    // Order::create made nothing.
    $this->assertSame([], $updater->createCiviOrder($this->order(), 5, $directive, NULL));
    $this->assertSame(['Order::create returned no results for order 42'], $this->logger->messages('warning'));

    // Order::create gave no contribution id.
    FakeCivicrm::on('Order', 'create', [['contribution_id' => NULL], ['id' => 1]]);
    $this->assertSame([], $updater->createCiviOrder($this->order(), 5, $directive, NULL));
    FakeCivicrm::on('Order', 'create', ['not a row']);
    $this->assertSame([], $updater->createCiviOrder($this->order(), 5, $directive, NULL));
    $this->assertSame([], FakeCivicrm::calls('Payment', 'create'));
    $this->assertSame([], FakeCivicrm::calls('LineItem', 'get'));

    // CiviCRM refused.
    FakeCivicrm::on('Order', 'create', new \CRM_Core_Exception('refused'));
    $this->assertSame([], $updater->createCiviOrder($this->order(), 5, $directive, NULL));
    $this->assertSame(['Error creating CiviCRM order for Commerce order 42: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::createCiviOrder
   * @legacy-covers ::buildLineItem
   */
  #[DataProvider('unprocessableProvider')]
  public function testUnprocessableDirective(array $state, array $directive, ?string $warning): void {
    $this->assertSame([], $this->buildUpdater($state)->createCiviOrder($this->order(), 5, [$directive], NULL));
    $this->assertSame($warning === NULL ? ['No processable financial directives for order 42'] : [$warning, 'No processable financial directives for order 42'], $this->logger->messages('warning'));
    $this->assertSame([], FakeCivicrm::$actions);
  }

  public static function unprocessableProvider(): array {
    return [
      'a membership type CiviCRM does not have' => [
        [], ['type' => 'membership', 'membership_type' => 'Weekly'],
        'Cannot resolve membership type "Weekly" (order 42) - skipping directive',
      ],
      'a membership without its type' => [
        [], ['type' => 'membership'],
        'Cannot resolve membership type "" (order 42) - skipping directive',
      ],
      'a membership type without details' => [
        ['membership_type_details' => []], ['type' => 'membership', 'membership_type' => 'Print'],
        NULL,
      ],
      'a membership without a financial type' => [
        [], ['type' => 'membership', 'membership_type' => 'Online'],
        'No financial type for membership directive (order 42) - skipping',
      ],
      'an event without its event' => [
        [], ['type' => 'event'],
        'Event directive without event_id (order 42) - skipping',
      ],
      'an event without a financial type' => [
        ['financial_types' => []], ['type' => 'event', 'event_id' => 3],
        'No financial type for event directive (order 42) - skipping',
      ],
      'a contribution of a financial type CiviCRM does not have' => [
        [], ['type' => 'contribution', 'financial_type' => 'Shop'],
        'Cannot resolve financial type "Shop" (order 42) - skipping directive',
      ],
      'a contribution without a financial type' => [
        [], ['type' => 'contribution'],
        'Cannot resolve financial type "" (order 42) - skipping directive',
      ],
      'a directive of another kind' => [
        [], ['type' => 'mailing', 'group' => 'newsletter'],
        NULL,
      ],
    ];
  }

  /**
   * @legacy-covers ::buildLineItem
   */
  public function testLineItemDefaults(): void {
    $this->civicrmOrder();
    $this->buildUpdater()->createCiviOrder($this->order(), 5, [
      ['type' => 'event', 'event_id' => '3', 'financial_type' => 'Donation', 'amount' => '9.00', 'quantity' => 0],
      ['type' => 'contribution', 'financial_type' => 'Donation'],
    ], NULL);
    $this->assertSame([
      [
        'entity_table' => 'civicrm_participant',
        'financial_type_id' => 1,
        'label' => 'Event #3',
        'qty' => 1,
        'unit_price' => '9.00',
        'line_total_inclusive' => '9.00',
        'entity_id.event_id' => 3,
        'entity_id.status_id:name' => 'Registered',
        'entity_id.source' => 'Commerce Order #42',
      ],
      [
        'financial_type_id' => 1,
        'label' => '',
        'qty' => 1,
        'unit_price' => '0.00',
        'line_total_inclusive' => '0',
      ],
    ], $this->sentLines());
    // The currency of no directive: EUR.
    $this->assertSame('EUR', $this->sentContribution()['currency']);
  }

  /**
   * @legacy-covers ::buildLineItem
   * @legacy-covers ::resolveMembershipDates
   * @legacy-covers ::reassertMembershipDates
   */
  public function testDispatchedMembershipDates(): void {
    $today = (new \DateTimeImmutable())->format('Y-m-d');
    $this->dispatcher->addListener(CommerceCivicrmEvents::MEMBERSHIP_DATES, static function (MembershipDatesEvent $event): void {
      $event->setDates(['end_date' => $event->getMembershipType()['id'] === 3 ? '2027-01-31' : NULL]);
    });
    $this->civicrmOrder([['civicrm_participant', 12], ['civicrm_membership', 9], ['civicrm_membership', 10], ['civicrm_membership', 11], ['civicrm_membership', 13]]);
    FakeCivicrm::on('Membership', 'get', static fn (FakeAction $call): array => match ($call->whereValue('id')) {
      9 => [['membership_type_id' => 3, 'end_date' => '2026-12-31']],
      10 => [['membership_type_id' => 3, 'end_date' => '2027-01-31']],
      11 => [['membership_type_id' => 4, 'end_date' => '2026-12-31']],
      13 => [],
    });

    $records = $this->buildUpdater(['date_mode' => 'dispatch', 'existing_memberships' => [4 => ['id' => 11]], 'financial_types' => ['Member Dues' => 2]])->createCiviOrder($this->order(), 5, [
      ['type' => 'membership', 'membership_type' => 'Print', 'amount' => '10.00', 'label' => 'Print'],
      ['type' => 'membership', 'membership_type' => 'Online', 'financial_type' => 'Member Dues', 'amount' => '5.00', 'label' => 'Online'],
    ], NULL);

    $this->assertSame(['contributions' => [300], 'participants' => [12], 'memberships' => [9, 10, 11, 13]], $records);
    $lines = $this->sentLines();
    $this->assertSame(['entity_id.join_date' => $today, 'entity_id.start_date' => $today, 'entity_id.end_date' => '2027-01-31'], array_intersect_key($lines[0], array_flip(['entity_id.join_date', 'entity_id.start_date', 'entity_id.end_date'])));
    // A renewal in dispatch mode: no join or start date; no end date dispatched.
    $this->assertSame(11, $lines[1]['entity_id']);
    $this->assertArrayNotHasKey('entity_id.join_date', $lines[1]);
    $this->assertArrayNotHasKey('entity_id.end_date', $lines[1]);
    $dates = $this->eventsOf(CommerceCivicrmEvents::MEMBERSHIP_DATES);
    $this->assertFalse($dates[0]->isRenewal());
    $this->assertTrue($dates[1]->isRenewal());

    // Only membership 9, of the dispatched type with another end date, is
    // re-asserted.
    $updates = FakeCivicrm::calls('Membership', 'update');
    $this->assertCount(1, $updates);
    $this->assertSame(9, $updates[0]->whereValue('id'));
    $this->assertSame(['join_date' => $today, 'start_date' => $today, 'end_date' => '2027-01-31'], $updates[0]->values());
    $this->assertSame(['Re-asserted dispatched dates on membership 9 (end_date 2027-01-31)'], array_values(array_filter($this->logger->messages('info'), static fn (string $message): bool => str_starts_with($message, 'Re-asserted'))));
  }

  /**
   * @legacy-covers ::reassertMembershipDates
   * @legacy-covers ::getContributionLineEntities
   */
  public function testReassertMembershipDatesRefused(): void {
    $this->dispatcher->addListener(CommerceCivicrmEvents::MEMBERSHIP_DATES, static function (MembershipDatesEvent $event): void {
      $event->setDates(['end_date' => '2027-01-31']);
    });
    $this->civicrmOrder([['civicrm_membership', 9]]);
    FakeCivicrm::on('Membership', 'get', new \CRM_Core_Exception('refused'));

    $records = $this->buildUpdater(['date_mode' => 'dispatch'])->createCiviOrder($this->order(), 5, [['type' => 'membership', 'membership_type' => 'Print', 'amount' => '10.00']], NULL);
    $this->assertSame(['contributions' => [300], 'memberships' => [9]], $records);
    $this->assertSame(['Error re-asserting membership dates on contribution 300: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::getContributionLineEntities
   */
  public function testGetContributionLineEntities(): void {
    FakeCivicrm::on('LineItem', 'get', [
      ['entity_table' => 'civicrm_membership', 'entity_id' => 9],
      ['entity_table' => 'civicrm_contribution', 'entity_id' => 300],
      ['entity_table' => NULL, 'entity_id' => 1],
    ]);
    $updater = $this->buildUpdater();
    $this->assertSame([['entity_table' => 'civicrm_membership', 'entity_id' => 9]], $updater->getContributionLineEntities(300));
    $this->assertSame(300, FakeCivicrm::calls('LineItem', 'get')[0]->whereValue('contribution_id'));

    FakeCivicrm::on('LineItem', 'get', new \CRM_Core_Exception('refused'));
    $this->assertSame([], $updater->getContributionLineEntities(300));
    $this->assertSame(['Error loading line items of contribution 300: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::processCancellation
   * @legacy-covers ::getContributionLineEntities
   */
  public function testProcessCancellation(): void {
    FakeCivicrm::on('LineItem', 'get', static fn (FakeAction $call): array => array_map(
      static fn (array $line): array => ['entity_table' => $line[0], 'entity_id' => $line[1]],
      $call->whereValue('contribution_id') === 300
        ? [['civicrm_membership', 9], ['civicrm_participant', 12]]
        : [['civicrm_membership', 9], ['civicrm_membership', 10], ['civicrm_participant', 13], ['civicrm_participant', 14], ['civicrm_note', 1]],
    ));
    $order = $this->order([
      $this->item(['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'newsletter']),
      $this->item(['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'offers']),
      $this->item(['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'nowhere']),
      $this->item(['enabled' => TRUE, 'entity' => 'contribution', 'financial_type' => 'Donation']),
    ]);

    $updater = $this->buildUpdater([
      'all_contributions' => [300, 310],
      'cancelled_contributions' => [300, 310],
      'cancel_membership' => [10 => FALSE],
      'cancel_participant' => [14 => new \RuntimeException('locked')],
    ]);
    $cancelled = $updater->processCancellation($order, ['transition' => 'cancel']);

    $this->assertSame(['memberships' => [9], 'participants' => [12, 13], 'contributions' => [300, 310], 'mailings' => [8, 11]], $cancelled);
    $this->assertSame(['cancelMembershipById', 'cancelParticipant', 'cancelMembershipById', 'cancelParticipant', 'unsubscribe', 'unsubscribe'], array_column($this->collaborators, 0));
    $this->assertSame(['Error cancelling civicrm_participant 14 for order 42: locked'], $this->logger->messages('error'));
    $event = $this->eventsOf(CommerceCivicrmEvents::ORDER_CANCELLED)[0];
    $this->assertInstanceOf(OrderProcessedEvent::class, $event);
    $this->assertSame(['transition' => 'cancel', 'phase' => 'cancel'], $event->getContext());
    $this->assertSame($cancelled, $event->getRecords());
  }

  /**
   * @legacy-covers ::processCancellation
   */
  public function testProcessCancellationWithoutContribution(): void {
    // A cart, or a placed order never paid: nothing is written.
    $order = $this->order([$this->item(['enabled' => TRUE, 'entity' => 'mailing', 'group' => 'newsletter'])]);
    $this->assertSame([], $this->buildUpdater()->processCancellation($order));
    $this->assertSame('No contribution found for order 42 - nothing to cancel', $this->logger->messages('info')[0]);
    $this->assertSame([], $this->collaborators, 'No group member removed');
    $this->assertSame([], $this->eventsOf(CommerceCivicrmEvents::ORDER_CANCELLED));

    // Contributions found, none of them cancelled.
    $this->assertSame([], $this->buildUpdater(['all_contributions' => [300], 'unsubscribe' => FALSE])->processCancellation($this->order()));
  }

  /**
   * @legacy-covers ::processCancellation
   */
  public function testProcessCancellationSkipped(): void {
    $this->assertSame([], $this->buildUpdater(['ready' => FALSE])->processCancellation($this->order()));
    $this->assertSame(['CiviCRM is not available - skipping cancellation for order 42'], $this->logger->messages('error'));

    $this->assertSame([], $this->buildUpdater(['contact' => NULL])->processCancellation($this->order()));
    $this->assertSame([], $this->eventsOf(CommerceCivicrmEvents::ORDER_CANCELLED));
  }

  /**
   * The states that count as paid are the ones order.paid_states names.
   *
   * @legacy-covers ::isOrderPaid
   */
  public function testPaidStatesComeFromTheSettings(): void {
    $this->civicrmOrder();
    $updater = $this->buildUpdater(['order' => ['paid_states' => ['delivery_setup']]]);
    $directives = [['type' => 'contribution', 'financial_type' => 'Donation', 'amount' => '5.00']];

    $updater->createCiviOrder($this->order([], ['state' => 'delivery_setup', 'balance' => new Price('5.00', 'HUF')]), 5, $directives, NULL);
    $this->assertCount(1, FakeCivicrm::calls('Payment', 'create'), 'A state the settings name is paid');

    $updater->createCiviOrder($this->order([], ['state' => 'shipped', 'balance' => new Price('5.00', 'HUF')]), 5, $directives, NULL);
    $this->assertCount(1, FakeCivicrm::calls('Payment', 'create'), 'A state they do not name is not');
  }

  /**
   * @legacy-covers ::recordTransition
   */
  public function testRecordTransition(): void {
    FakeCivicrm::table('Activity', []);
    $order = $this->order([], ['state' => 'pending', 'balance' => new Price('10.00', 'HUF')]);
    $recorded = ['activity_type' => 'WS_Order_Transition'];
    $activity = static fn (string $subject): array => [
      'activity_type_id:name' => 'WS_Order_Transition',
      'subject' => $subject,
      'source_contact_id' => 5,
      'target_contact_id' => [5],
      'status_id:name' => 'Completed',
      'activity_date_time' => date('Y-m-d H:i:s', self::REQUEST_TIME),
    ];

    // Before payment there is no contribution: no source record.
    $this->assertSame(1, $this->buildUpdater(['order' => $recorded])->recordTransition($order, 'place'));
    // From paid on, the contribution is the source record.
    $updater = $this->buildUpdater(['existing_contribution' => 300, 'order' => $recorded]);
    $this->assertSame(2, $updater->recordTransition($order, 'paid'));
    $this->assertSame(3, $updater->recordTransition($order, 'cancel'));
    $this->assertSame([
      1 => $activity('order 42: place') + ['id' => 1],
      2 => $activity('order 42: paid') + ['source_record_id' => 300, 'id' => 2],
      3 => $activity('order 42: cancel') + ['source_record_id' => 300, 'id' => 3],
    ], FakeCivicrm::rows('Activity'));

    // The same transition again: none created.
    $this->assertNull($updater->recordTransition($order, 'paid'));
    $this->assertCount(3, FakeCivicrm::rows('Activity'));
    $this->assertContains('Activity for order 42 transition paid already exists: 2 - skipping', $this->logger->messages('info'));

    // A cancel of an order without a contribution, and no activity type: nothing.
    $this->assertNull($this->buildUpdater(['order' => $recorded])->recordTransition($this->order([], ['state' => 'canceled']), 'cancel'));
    $this->assertNull($this->buildUpdater()->recordTransition($order, 'place'));
    $this->assertCount(3, FakeCivicrm::rows('Activity'));
    $this->assertCount(4, FakeCivicrm::calls('Activity', 'get'));

    // CiviCRM refuses it: logged.
    FakeCivicrm::on('Activity', 'create', new \RuntimeException('refused'));
    $this->assertNull($this->buildUpdater(['order' => $recorded])->recordTransition($order, 'shipped'));
    $this->assertSame(['Error recording order 42 transition shipped: refused'], $this->logger->messages('error'));
  }

  /**
   * A transition chained inside the paid transition, recorded before that
   * transition's processing: the paid order gets its contribution first.
   *
   * @legacy-covers ::recordTransition
   */
  public function testRecordTransitionOfAPaidOrderWithoutContribution(): void {
    FakeCivicrm::table('Activity', []);
    $this->civicrmOrder();
    $order = $this->order([$this->item(['enabled' => TRUE, 'entity' => 'contribution', 'financial_type' => 'Donation'])], ['state' => 'delivery_setup']);
    $updater = $this->buildUpdater([
      'existing_contribution' => static fn (): ?int => FakeCivicrm::calls('Order', 'create') ? 300 : NULL,
      'order' => ['activity_type' => 'WS_Order_Transition', 'paid_states' => ['delivery_setup']],
    ]);

    $this->assertSame(1, $updater->recordTransition($order, 'setup_delivery'));
    $this->assertCount(1, FakeCivicrm::calls('Order', 'create'));
    $this->assertCount(1, FakeCivicrm::calls('Payment', 'create'));
    $this->assertSame(['transition' => 'setup_delivery', 'phase' => 'create'], $this->eventsOf(CommerceCivicrmEvents::ORDER_PROCESSED)[0]->getContext());
    $this->assertSame(300, FakeCivicrm::rows('Activity')[1]['source_record_id']);
  }

  /**
   * @legacy-covers ::recordTransition
   */
  public function testRecordTransitionSkipped(): void {
    $recorded = ['activity_type' => 'WS_Order_Transition'];
    $this->assertNull($this->buildUpdater(['ready' => FALSE, 'order' => $recorded])->recordTransition($this->order(), 'place'));
    $this->assertSame(['CiviCRM is not available - skipping transition place of order 42'], $this->logger->messages('error'));
    $this->assertNull($this->buildUpdater(['contact' => NULL, 'order' => $recorded])->recordTransition($this->order(), 'place'));
    $this->assertSame([], FakeCivicrm::calls('Activity'));
  }

  /**
   * @legacy-covers ::replayOrder
   */
  public function testReplayOrder(): void {
    FakeCivicrm::table('Activity', []);
    $this->civicrmOrder();
    $item = $this->item(['enabled' => TRUE, 'entity' => 'contribution', 'financial_type' => 'Donation']);
    $recorded = ['activity_type' => 'WS_Order_Transition', 'record_transitions' => ['place', 'paid', 'cancel']];

    // A paid order without a contribution: it is created, its payment
    // recorded, and the transition into its state recorded.
    $created = static fn (): ?int => FakeCivicrm::calls('Order', 'create') ? 300 : NULL;
    $records = $this->buildUpdater(['existing_contribution' => $created, 'order' => $recorded])->replayOrder($this->order([$item], ['state' => 'paid']), ['trigger' => 'drush']);
    $this->assertSame(['contributions' => [300], 'activities' => [1]], $records);
    $this->assertCount(1, FakeCivicrm::calls('Order', 'create'));
    $this->assertCount(1, FakeCivicrm::calls('Payment', 'create'));
    $this->assertSame(['order 42: paid', 300], [FakeCivicrm::rows('Activity')[1]['subject'], FakeCivicrm::rows('Activity')[1]['source_record_id']]);
    $this->assertSame(['trigger' => 'drush', 'transition' => 'paid', 'to_state' => 'paid', 'phase' => 'create'], $this->eventsOf(CommerceCivicrmEvents::ORDER_PROCESSED)[0]->getContext());

    // Replayed again: nothing twice.
    $records = $this->buildUpdater(['existing_contribution' => 300, 'order' => $recorded])->replayOrder($this->order([$item], ['state' => 'paid']));
    $this->assertSame(['contributions' => [300]], $records);
    $this->assertCount(1, FakeCivicrm::calls('Order', 'create'));
    $this->assertCount(1, FakeCivicrm::rows('Activity'));

    // A placed order never paid: no contribution, the place activity.
    $records = $this->buildUpdater(['order' => $recorded])->replayOrder($this->order([$item], ['state' => 'pending', 'balance' => new Price('10.00', 'HUF')]));
    $this->assertSame(['activities' => [2]], $records);
    $this->assertCount(1, FakeCivicrm::calls('Order', 'create'));

    // A cancelled order: its contribution cancelled, the cancel activity.
    $records = $this->buildUpdater(['existing_contribution' => 300, 'all_contributions' => [300], 'cancelled_contributions' => [300], 'order' => $recorded])->replayOrder($this->order([$item], ['state' => 'canceled']));
    $this->assertSame(['contributions' => [300], 'activities' => [3]], $records);

    // A cart: nothing.
    $this->assertSame([], $this->buildUpdater(['order' => $recorded])->replayOrder($this->order([$item], ['state' => 'draft', 'balance' => new Price('0', 'HUF')])));
    $info = $this->logger->messages('info');
    $this->assertSame('Order 42 is in its initial state draft - nothing to replay', end($info));
    $this->assertCount(1, FakeCivicrm::calls('Order', 'create'));
    $this->assertCount(3, FakeCivicrm::rows('Activity'));
  }

}
