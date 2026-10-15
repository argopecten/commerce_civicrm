<?php

namespace Drupal\commerce_civicrm\Service;

use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\ContributionParamsEvent;
use Drupal\commerce_civicrm\Event\MembershipDatesEvent;
use Drupal\commerce_civicrm\Event\OrderItemDirectivesEvent;
use Drupal\commerce_civicrm\Event\OrderProcessedEvent;
use Drupal\commerce_civicrm\Util\AmountSplitter;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Processes Commerce orders into CiviCRM records.
 *
 * One order produces at most one CiviCRM contribution, created through the
 * CiviCRM Order API with one line item per directive: membership line items
 * (entity_table civicrm_membership), participant line items for event
 * products, and plain contribution line items. Directives are resolved from
 * each order item's product field_civicrm configuration and can be altered
 * or expanded by OrderItemDirectivesEvent subscribers. Mailing directives are
 * handled outside the contribution (GroupContact records).
 */
class OrderCivicrmUpdater {

  /**
   * The logger service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Constructs an OrderCivicrmUpdater object.
   */
  public function __construct(
    LoggerChannelFactoryInterface $logger_factory,
    protected readonly CivicrmHelper $civicrmHelper,
    protected readonly ContactUpdater $contactUpdater,
    protected readonly ContributionUpdater $contributionUpdater,
    protected readonly MembershipUpdater $membershipUpdater,
    protected readonly MailingUpdater $mailingUpdater,
    protected readonly ParticipantUpdater $participantUpdater,
    protected readonly EventDispatcherInterface $eventDispatcher,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly TimeInterface $time,
  ) {
    $this->logger = $logger_factory->get('commerce_civicrm');
  }

  /**
   * Processes an order and creates the appropriate CiviCRM records.
   *
   * Idempotent per order: if a contribution linked to the order already
   * exists, no new records are created.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The commerce order to process.
   * @param array $context
   *   Processing context; transition info when triggered by a workflow
   *   transition. The 'phase' key is set to 'create' by this method.
   *
   * @return array
   *   Created (or already existing) CiviCRM record IDs keyed by type.
   */
  public function processOrder(OrderInterface $order, array $context = []): array {
    $context['phase'] = 'create';

    if (!$this->civicrmHelper->isReadyForOperations()) {
      $this->logger->error('CiviCRM is not available - skipping order @order_id processing', [
        '@order_id' => $order->id(),
      ]);
      return [];
    }

    $contact_id = $this->resolveContactId($order);
    if (!$contact_id) {
      return [];
    }

    $this->civicrmHelper->ensureCommerceOrderCustomFields();

    // Idempotency: one contribution per order.
    $existing_contribution_id = $this->contributionUpdater->findExistingContributionForOrder($order);
    if ($existing_contribution_id) {
      $this->logger->info('Contribution already exists for order @order_id: @contribution_id - skipping', [
        '@order_id' => $order->id(),
        '@contribution_id' => $existing_contribution_id,
      ]);
      return ['contributions' => [$existing_contribution_id]];
    }

    $directives = $this->buildOrderDirectives($order, $contact_id, $context);
    if ($directives === []) {
      $this->logger->info('Order @order_id has no CiviCRM-enabled items - nothing to do', [
        '@order_id' => $order->id(),
      ]);
      return [];
    }

    [$financial_directives, $mailing_directives] = $this->partitionDirectives($directives);

    $records = [];

    if ($financial_directives !== []) {
      $payment = $this->contributionUpdater->getLatestCompletedPayment($order);
      $records = $this->createCiviOrder($order, $contact_id, $financial_directives, $payment, $context);
    }

    foreach ($mailing_directives as $directive) {
      $group_id = $this->civicrmHelper->resolveGroupId($directive['group'] ?? NULL);
      if (!$group_id) {
        continue;
      }
      $success = $this->mailingUpdater->processMailingSubscriptionFromOrder(
        $contact_id,
        $group_id,
        $order,
        $directive['mailing_preferences'] ?? []
      );
      if ($success) {
        $records['mailings'][] = $group_id;
      }
    }

    $this->logger->info('Completed processing order @order_id. Created records: @records', [
      '@order_id' => $order->id(),
      '@records' => json_encode($records),
    ]);

    $this->eventDispatcher->dispatch(
      new OrderProcessedEvent($order, $contact_id, $records, $context),
      CommerceCivicrmEvents::ORDER_PROCESSED
    );

    return $records;
  }

  /**
   * Processes an order cancellation.
   *
   * Cancels the contribution linked to the order and the memberships and
   * participants created through its line items, and removes the contact
   * from mailing groups configured on the order's products. An order without
   * a contribution (a cart, or a placed order never paid) writes nothing.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The cancelled order.
   * @param array $context
   *   Processing context. The 'phase' key is set to 'cancel'.
   *
   * @return array
   *   Cancelled CiviCRM record IDs keyed by type.
   */
  public function processCancellation(OrderInterface $order, array $context = []): array {
    $context['phase'] = 'cancel';

    if (!$this->civicrmHelper->isReadyForOperations()) {
      $this->logger->error('CiviCRM is not available - skipping cancellation for order @order_id', [
        '@order_id' => $order->id(),
      ]);
      return [];
    }

    $contact_id = $this->resolveContactId($order);
    if (!$contact_id) {
      return [];
    }

    // Cancel exactly what was created: walk the line items of every
    // contribution linked to the order (initial and renewals). A paid
    // mailing-only order has no contribution; its mailing groups are still
    // removed below. A cart, or a placed order never paid, wrote nothing.
    // The cancelled order's state no longer tells whether it was paid; its
    // balance does.
    $contribution_ids = $this->contributionUpdater->findAllContributionsForOrder($order);
    if ($contribution_ids === []) {
      $balance = $order->getBalance();
      if ($balance === NULL || !($balance->isZero() || $balance->isNegative())) {
        $this->logger->info('No contribution found for order @order_id - nothing to cancel', [
          '@order_id' => $order->id(),
        ]);
        return [];
      }
      $this->logger->info('No contribution found for order @order_id - only mailing groups are removed', [
        '@order_id' => $order->id(),
      ]);
    }

    $cancelled = [];
    $seen = [];
    foreach ($contribution_ids as $contribution_id) {
      foreach ($this->getContributionLineEntities($contribution_id) as $line) {
        $key = $line['entity_table'] . ':' . $line['entity_id'];
        if (isset($seen[$key])) {
          continue;
        }
        $seen[$key] = TRUE;
        try {
          if ($line['entity_table'] === 'civicrm_membership') {
            if ($this->membershipUpdater->cancelMembershipById((int) $line['entity_id'], $order)) {
              $cancelled['memberships'][] = (int) $line['entity_id'];
            }
          }
          elseif ($line['entity_table'] === 'civicrm_participant') {
            if ($this->participantUpdater->cancelParticipant((int) $line['entity_id'], $order)) {
              $cancelled['participants'][] = (int) $line['entity_id'];
            }
          }
        }
        catch (\Throwable $e) {
          $this->logger->error('Error cancelling @table @id for order @order_id: @error', [
            '@table' => $line['entity_table'],
            '@id' => $line['entity_id'],
            '@order_id' => $order->id(),
            '@error' => $e->getMessage(),
          ]);
        }
      }
    }

    if ($contribution_ids !== []) {
      $cancelled_contributions = $this->contributionUpdater->cancelContributionsFromOrder($order);
      if ($cancelled_contributions !== []) {
        $cancelled['contributions'] = $cancelled_contributions;
      }
    }

    // Mailing groups are not linked to the contribution; re-derive them from
    // the order's directives.
    foreach ($this->buildOrderDirectives($order, $contact_id, $context) as $directive) {
      if (($directive['type'] ?? NULL) !== 'mailing') {
        continue;
      }
      $group_id = $this->civicrmHelper->resolveGroupId($directive['group'] ?? NULL);
      if ($group_id && $this->mailingUpdater->removeContactFromMailingGroup($contact_id, $group_id)) {
        $cancelled['mailings'][] = $group_id;
      }
    }

    $this->logger->info('Completed cancellation processing for order @order_id. Cancelled records: @records', [
      '@order_id' => $order->id(),
      '@records' => json_encode($cancelled),
    ]);

    $this->eventDispatcher->dispatch(
      new OrderProcessedEvent($order, $contact_id, $cancelled, $context),
      CommerceCivicrmEvents::ORDER_CANCELLED
    );

    return $cancelled;
  }

  /**
   * Records an order's workflow transition as a CiviCRM activity.
   *
   * One activity of the type order.activity_type names, subject
   * "order <id>: <transition>", with the buyer as source and target contact,
   * status Completed, dated at the time of recording. The order's contribution
   * is its source record once one exists; a paid order without one gets it
   * first, as processOrder() makes it. A transition of order.cancel_transitions
   * on an order without a contribution records nothing, and an activity with
   * the same subject already present is not created again.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param string $transition_id
   *   The workflow transition ID.
   *
   * @return int|null
   *   The ID of the activity created, or NULL when none was.
   */
  public function recordTransition(OrderInterface $order, string $transition_id): ?int {
    $settings = $this->configFactory->get('commerce_civicrm.settings');
    $activity_type = (string) $settings->get('order.activity_type');
    if ($activity_type === '') {
      return NULL;
    }

    if (!$this->civicrmHelper->isReadyForOperations()) {
      $this->logger->error('CiviCRM is not available - skipping transition @transition of order @order_id', [
        '@transition' => $transition_id,
        '@order_id' => $order->id(),
      ]);
      return NULL;
    }

    $contact_id = $this->resolveContactId($order);
    if (!$contact_id) {
      return NULL;
    }

    $this->civicrmHelper->ensureCommerceOrderCustomFields();
    $contribution_id = $this->contributionUpdater->findExistingContributionForOrder($order);
    if (!$contribution_id) {
      if (in_array($transition_id, $settings->get('order.cancel_transitions') ?: [], TRUE)) {
        return NULL;
      }
      // A transition applied while the order's paid transition is still
      // being handled (site code chaining the next ones) comes before that
      // transition's processing: the paid order gets its contribution first.
      if ($this->isOrderPaid($order)) {
        $this->processOrder($order, ['transition' => $transition_id]);
        $contribution_id = $this->contributionUpdater->findExistingContributionForOrder($order);
      }
    }

    $subject = 'order ' . $order->id() . ': ' . $transition_id;
    try {
      $existing = \Civi\Api4\Activity::get(FALSE)
        ->addSelect('id')
        ->addWhere('activity_type_id:name', '=', $activity_type)
        ->addWhere('subject', '=', $subject)
        ->setLimit(1)
        ->execute()
        ->first();
      if ($existing) {
        $this->logger->info('Activity for order @order_id transition @transition already exists: @activity_id - skipping', [
          '@order_id' => $order->id(),
          '@transition' => $transition_id,
          '@activity_id' => $existing['id'],
        ]);
        return NULL;
      }

      $values = [
        'activity_type_id:name' => $activity_type,
        'subject' => $subject,
        'source_contact_id' => $contact_id,
        'target_contact_id' => [$contact_id],
        'status_id:name' => 'Completed',
        'activity_date_time' => DrupalDateTime::createFromTimestamp($this->time->getRequestTime())->format('Y-m-d H:i:s'),
      ];
      if ($contribution_id) {
        $values['source_record_id'] = $contribution_id;
      }
      $created = \Civi\Api4\Activity::create(FALSE)
        ->setValues($values)
        ->execute()
        ->first();

      $activity_id = isset($created['id']) ? (int) $created['id'] : NULL;
      $this->logger->info('Recorded order @order_id transition @transition as activity @activity_id', [
        '@order_id' => $order->id(),
        '@transition' => $transition_id,
        '@activity_id' => $activity_id,
      ]);
      return $activity_id;
    }
    catch (\Throwable $e) {
      $this->logger->error('Error recording order @order_id transition @transition: @error', [
        '@order_id' => $order->id(),
        '@transition' => $transition_id,
        '@error' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Replays an order's current state into CiviCRM.
   *
   * The transition leading into the order's current state decides: one of
   * order.cancel_transitions cancels the contribution; otherwise a paid order
   * without a contribution gets it, with its payment recorded. The activity
   * of that transition is recorded when order.record_transitions names it;
   * activities of earlier transitions are not recreated. An order in its
   * workflow's initial state (a cart) writes nothing.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param array $context
   *   Processing context.
   *
   * @return array
   *   Created, existing or cancelled CiviCRM record IDs keyed by type, with
   *   the activity created under 'activities'.
   */
  public function replayOrder(OrderInterface $order, array $context = []): array {
    $state = $order->getState();
    $transition_id = NULL;
    foreach ($state->getWorkflow()->getTransitions() as $id => $transition) {
      if ($transition->getToState()->getId() === $state->getId()) {
        $transition_id = (string) $id;
        break;
      }
    }
    if ($transition_id === NULL) {
      $this->logger->info('Order @order_id is in its initial state @state - nothing to replay', [
        '@order_id' => $order->id(),
        '@state' => $state->getId(),
      ]);
      return [];
    }

    $settings = $this->configFactory->get('commerce_civicrm.settings');
    $context += ['transition' => $transition_id, 'to_state' => $state->getId()];

    $records = [];
    if (in_array($transition_id, $settings->get('order.cancel_transitions') ?: [], TRUE)) {
      $records = $this->processCancellation($order, $context);
    }
    elseif ($this->isOrderPaid($order)) {
      $records = $this->processOrder($order, $context);
    }

    if (in_array($transition_id, $settings->get('order.record_transitions') ?: [], TRUE)) {
      $activity_id = $this->recordTransition($order, $transition_id);
      if ($activity_id) {
        $records['activities'][] = $activity_id;
      }
    }

    return $records;
  }

  /**
   * Resolves the CiviCRM contact for an order.
   *
   * Uses the UFMatch of the order's customer.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return int|null
   *   The contact ID, or NULL if it cannot be resolved.
   */
  public function resolveContactId(OrderInterface $order): ?int {
    $customer = $order->getCustomer();
    if ($customer && !$customer->isAnonymous()) {
      $contact_id = $this->contactUpdater->getContactIdByUser($customer);
      if ($contact_id) {
        return $contact_id;
      }
    }

    $this->logger->warning('Could not resolve a CiviCRM contact for order @order_id (customer @uid)', [
      '@order_id' => $order->id(),
      '@uid' => $customer ? $customer->id() : 'none',
    ]);
    return NULL;
  }

  /**
   * Builds the CiviCRM directives for all items of an order.
   *
   * For each order item the default directive is derived from the product's
   * field_civicrm configuration, then OrderItemDirectivesEvent lets
   * subscribers replace or expand it (e.g. bundle component splitting).
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param int $contact_id
   *   The CiviCRM contact ID.
   * @param array $context
   *   Processing context.
   *
   * @return array
   *   A flat list of directives.
   *
   * @see \Drupal\commerce_civicrm\Event\OrderItemDirectivesEvent
   */
  public function buildOrderDirectives(OrderInterface $order, int $contact_id, array $context = []): array {
    $directives = [];
    foreach ($order->getItems() as $order_item) {
      $item_directives = $this->buildDefaultDirectives($order_item);

      $event = new OrderItemDirectivesEvent($order, $order_item, $contact_id, $item_directives, $context);
      $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::ORDER_ITEM_DIRECTIVES);

      foreach ($event->getDirectives() as $directive) {
        $directives[] = $directive;
      }
    }
    return $directives;
  }

  /**
   * Builds the default directives for one order item from field_civicrm.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $order_item
   *   The order item.
   *
   * @return array
   *   Zero or one directive.
   */
  protected function buildDefaultDirectives(OrderItemInterface $order_item): array {
    $variation = $order_item->getPurchasedEntity();
    if (!$variation || !method_exists($variation, 'getProduct')) {
      return [];
    }
    $product = $variation->getProduct();
    if (!$product) {
      return [];
    }

    $settings = $this->getCivicrmProductSettings($product);
    if (empty($settings['enabled'])) {
      return [];
    }

    $total_price = $order_item->getTotalPrice();
    if (!$total_price) {
      return [];
    }

    $directive = [
      'type' => $settings['entity'],
      'amount' => $total_price->getNumber(),
      'currency' => $total_price->getCurrencyCode(),
      'quantity' => (int) $order_item->getQuantity(),
      'unit_price' => $order_item->getUnitPrice()?->getNumber() ?? $total_price->getNumber(),
      'label' => $order_item->getTitle(),
      'order_item_id' => (int) $order_item->id(),
    ];

    switch ($settings['entity']) {
      case 'membership':
        $directive['membership_type'] = $settings['membership_type'];
        $directive['financial_type'] = $settings['financial_type'];
        break;

      case 'contribution':
        $directive['financial_type'] = $settings['financial_type'];
        break;

      case 'event':
        $directive['event_id'] = $settings['event_id'];
        $directive['participant_role_id'] = $settings['participant_role_id'];
        $directive['financial_type'] = $settings['financial_type'];
        break;

      case 'mailing':
        $directive['group'] = $settings['group'];
        $directive['mailing_preferences'] = $settings['mailing_preferences'] ?? [];
        break;

      default:
        return [];
    }

    return [$directive];
  }

  /**
   * Splits directives into financial (contribution-producing) and mailing.
   *
   * @param array $directives
   *   The directives.
   *
   * @return array
   *   A two-element array: [financial directives, mailing directives].
   */
  protected function partitionDirectives(array $directives): array {
    $financial = [];
    $mailing = [];
    foreach ($directives as $directive) {
      if (($directive['type'] ?? NULL) === 'mailing') {
        $mailing[] = $directive;
      }
      elseif (in_array($directive['type'] ?? NULL, ['membership', 'contribution', 'event'], TRUE)) {
        $financial[] = $directive;
      }
    }
    return [$financial, $mailing];
  }

  /**
   * Creates one CiviCRM contribution (with line items) via the Order API.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param int $contact_id
   *   The CiviCRM contact ID.
   * @param array $directives
   *   The financial directives.
   * @param \Drupal\commerce_payment\Entity\PaymentInterface|null $payment
   *   The Commerce payment this contribution reflects, if any.
   * @param array $context
   *   Processing context.
   * @param string|null $total_override
   *   Optional total amount overriding the directive sum (used for renewals
   *   where the charge may differ from the catalog prices).
   *
   * @return array
   *   Created CiviCRM record IDs keyed by type.
   */
  public function createCiviOrder(OrderInterface $order, int $contact_id, array $directives, ?PaymentInterface $payment, array $context = [], ?string $total_override = NULL): array {
    $is_renewal = ($context['phase'] ?? NULL) === 'renewal';

    if ($total_override !== NULL) {
      $directives = $this->scaleDirectiveAmounts($directives, $total_override);
    }

    $line_items = [];
    $total = '0';
    $currency = NULL;
    $header_financial_type_id = NULL;

    foreach ($directives as $directive) {
      $line = $this->buildLineItem($order, $contact_id, $directive, $is_renewal);
      if ($line === NULL) {
        continue;
      }
      $line_items[] = $line;
      $total = bcadd($total, $line['line_total_inclusive'], 2);
      $currency = $currency ?? $directive['currency'] ?? NULL;
      $header_financial_type_id = $header_financial_type_id ?? $line['financial_type_id'];
    }

    if ($line_items === []) {
      $this->logger->warning('No processable financial directives for order @order_id', [
        '@order_id' => $order->id(),
      ]);
      return [];
    }

    $timestamp = $payment?->getCompletedTime()
      ?: ($order->getCompletedTime() ?: $this->time->getRequestTime());
    $receive_date = DrupalDateTime::createFromTimestamp($timestamp)->format('Y-m-d H:i:s');

    // The Order API always creates the contribution as Pending and computes
    // the total from the line items; a follow-up Payment records the money
    // and flips the contribution (and its memberships/participants) to
    // Completed with proper financial transactions.
    $contribution_values = [
      'contact_id' => $contact_id,
      'financial_type_id' => $header_financial_type_id,
      'currency' => $currency ?: 'EUR',
      'receive_date' => $receive_date,
      'source' => 'Commerce Order #' . $order->id() . ($is_renewal ? ' (Renewal)' : ''),
      'Commerce_Order.commerce_order_id' => (int) $order->id(),
    ];

    if ($payment) {
      $contribution_values['Commerce_Order.commerce_payment_id'] = (int) $payment->id();
      if ($payment->getRemoteId()) {
        $contribution_values['trxn_id'] = $payment->getRemoteId();
      }
      $instrument_id = $this->contributionUpdater->getPaymentInstrumentId($payment);
      if ($instrument_id) {
        $contribution_values['payment_instrument_id'] = $instrument_id;
      }
    }

    $event = new ContributionParamsEvent($order, $contribution_values, $line_items, $payment, $context);
    $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::CONTRIBUTION_PARAMS);
    $contribution_values = $event->getContributionValues();
    $line_items = $event->getLineItems();

    try {
      $api = \Civi\Api4\Order::create(FALSE)
        ->setContributionValues($contribution_values);
      foreach ($line_items as $line) {
        $api->addLineItem($line);
      }
      $result = $api->execute();

      if ($result->count() === 0) {
        $this->logger->warning('Order::create returned no results for order @order_id', [
          '@order_id' => $order->id(),
        ]);
        return [];
      }

      $created = $result->first();
      $contribution_id = is_array($created) ? ($created['id'] ?? $created['contribution_id'] ?? NULL) : NULL;

      if ($contribution_id && $this->isOrderPaid($order)) {
        \Civi\Api4\Payment::create(FALSE)
          ->setValues(array_filter([
            'contribution_id' => $contribution_id,
            'total_amount' => $total,
            'trxn_date' => $receive_date,
            'trxn_id' => $payment?->getRemoteId(),
            'payment_instrument_id' => $contribution_values['payment_instrument_id'] ?? NULL,
          ]))
          ->execute();
      }

      $records = [];
      if ($contribution_id) {
        // CiviCRM's payment-completion actions renew memberships by one term,
        // overriding explicitly supplied end dates. When dates were
        // dispatched (site-authoritative expiry), re-assert them now.
        $this->reassertMembershipDates($contribution_id, $line_items);
      }
      if ($contribution_id) {
        $records['contributions'][] = (int) $contribution_id;
        foreach ($this->getContributionLineEntities((int) $contribution_id) as $line) {
          if ($line['entity_table'] === 'civicrm_membership') {
            $records['memberships'][] = (int) $line['entity_id'];
          }
          elseif ($line['entity_table'] === 'civicrm_participant') {
            $records['participants'][] = (int) $line['entity_id'];
          }
        }
        $records['memberships'] = array_values(array_unique($records['memberships'] ?? []));
        $records['participants'] = array_values(array_unique($records['participants'] ?? []));
        $records = array_filter($records);
      }

      return $records;
    }
    catch (\Throwable $e) {
      $this->logger->error('Error creating CiviCRM order for Commerce order @order_id: @error', [
        '@order_id' => $order->id(),
        '@error' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Builds one Order API line item from a directive.
   *
   * Line items are flat LineItem arrays; values for the related entity
   * (membership, participant) are passed as entity_id.FIELD keys, and a
   * numeric entity_id makes the Order API update that entity instead of
   * creating one (membership renewal).
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param int $contact_id
   *   The CiviCRM contact ID.
   * @param array $directive
   *   The directive.
   * @param bool $is_renewal
   *   Whether this line belongs to a renewal contribution.
   *
   * @return array|null
   *   The line item, or NULL when the directive cannot be processed.
   */
  protected function buildLineItem(OrderInterface $order, int $contact_id, array $directive, bool $is_renewal): ?array {
    $source = 'Commerce Order #' . $order->id() . ($is_renewal ? ' (Renewal)' : '');
    $qty = max(1, (int) ($directive['quantity'] ?? 1));
    // The Commerce amount includes the tax: the Order API splits it into
    // line_total and tax_amount by the Sales Tax account of the financial type
    // (none: no tax) and stores the line as quantity 1 at its net total.
    $line_total = $directive['amount'] ?? '0';
    $unit_price = $directive['unit_price'] ?? bcdiv($line_total, (string) $qty, 2);

    switch ($directive['type']) {
      case 'membership':
        $membership_type_id = $this->civicrmHelper->resolveMembershipTypeId($directive['membership_type'] ?? NULL);
        if (!$membership_type_id) {
          $this->logger->warning('Cannot resolve membership type "@type" (order @order_id) - skipping directive', [
            '@type' => $directive['membership_type'] ?? '',
            '@order_id' => $order->id(),
          ]);
          return NULL;
        }
        $membership_type = $this->membershipUpdater->getMembershipTypeDetails($membership_type_id);
        if (!$membership_type) {
          return NULL;
        }

        $financial_type_id = $this->civicrmHelper->resolveFinancialTypeId($directive['financial_type'] ?? NULL)
          ?: ($membership_type['financial_type_id'] ?? NULL);
        if (!$financial_type_id) {
          $this->logger->warning('No financial type for membership directive (order @order_id) - skipping', [
            '@order_id' => $order->id(),
          ]);
          return NULL;
        }

        $existing_membership = $this->membershipUpdater->findExistingMembership($contact_id, $membership_type_id);

        $line = [
          'membership_type_id' => $membership_type_id,
          'financial_type_id' => $financial_type_id,
          'label' => $directive['label'] ?? $membership_type['name'],
          'qty' => $qty,
          'unit_price' => $unit_price,
          'line_total_inclusive' => $line_total,
          'entity_id.source' => $source,
        ];
        if ($existing_membership) {
          $line['entity_id'] = (int) $existing_membership['id'];
        }

        foreach ($this->resolveMembershipDates($order, $directive, $membership_type, $existing_membership, $is_renewal || (bool) $existing_membership) as $key => $value) {
          if ($value !== NULL) {
            $line['entity_id.' . $key] = $value;
          }
        }

        return $line;

      case 'event':
        $event_id = $directive['event_id'] ?? NULL;
        if (!$event_id) {
          $this->logger->warning('Event directive without event_id (order @order_id) - skipping', [
            '@order_id' => $order->id(),
          ]);
          return NULL;
        }
        $financial_type_id = $this->civicrmHelper->resolveFinancialTypeId($directive['financial_type'] ?? NULL)
          ?: $this->civicrmHelper->resolveFinancialTypeId('Event Fee');
        if (!$financial_type_id) {
          $this->logger->warning('No financial type for event directive (order @order_id) - skipping', [
            '@order_id' => $order->id(),
          ]);
          return NULL;
        }

        $line = [
          'entity_table' => 'civicrm_participant',
          'financial_type_id' => $financial_type_id,
          'label' => $directive['label'] ?? ('Event #' . $event_id),
          'qty' => $qty,
          'unit_price' => $unit_price,
          'line_total_inclusive' => $line_total,
          'entity_id.event_id' => (int) $event_id,
          'entity_id.status_id:name' => 'Registered',
          'entity_id.source' => $source,
        ];
        if (!empty($directive['participant_role_id'])) {
          $line['entity_id.role_id'] = (int) $directive['participant_role_id'];
        }

        return $line;

      case 'contribution':
        $financial_type_id = $this->civicrmHelper->resolveFinancialTypeId($directive['financial_type'] ?? NULL);
        if (!$financial_type_id) {
          $this->logger->warning('Cannot resolve financial type "@type" (order @order_id) - skipping directive', [
            '@type' => $directive['financial_type'] ?? '',
            '@order_id' => $order->id(),
          ]);
          return NULL;
        }
        return [
          'financial_type_id' => $financial_type_id,
          'label' => $directive['label'] ?? '',
          'qty' => $qty,
          'unit_price' => $unit_price,
          'line_total_inclusive' => $line_total,
        ];
    }

    return NULL;
  }

  /**
   * Re-asserts dispatched membership dates after payment completion.
   *
   * @param int $contribution_id
   *   The created contribution.
   * @param array $line_items
   *   The line items sent to the Order API; membership lines carry the
   *   dispatched dates as entity_id.* keys.
   */
  protected function reassertMembershipDates(int $contribution_id, array $line_items): void {
    $dates_by_type = [];
    foreach ($line_items as $line) {
      if (empty($line['membership_type_id'])) {
        continue;
      }
      $dates = array_filter([
        'join_date' => $line['entity_id.join_date'] ?? NULL,
        'start_date' => $line['entity_id.start_date'] ?? NULL,
        'end_date' => $line['entity_id.end_date'] ?? NULL,
      ]);
      if (isset($dates['end_date'])) {
        $dates_by_type[(int) $line['membership_type_id']] = $dates;
      }
    }
    if ($dates_by_type === []) {
      return;
    }

    try {
      foreach ($this->getContributionLineEntities($contribution_id) as $line) {
        if ($line['entity_table'] !== 'civicrm_membership') {
          continue;
        }
        $membership = \Civi\Api4\Membership::get(FALSE)
          ->addSelect('membership_type_id', 'end_date')
          ->addWhere('id', '=', $line['entity_id'])
          ->execute()->first();
        $dates = $membership ? ($dates_by_type[(int) $membership['membership_type_id']] ?? NULL) : NULL;
        if (!$dates || ($membership['end_date'] ?? NULL) === $dates['end_date']) {
          continue;
        }
        \Civi\Api4\Membership::update(FALSE)
          ->addWhere('id', '=', $line['entity_id'])
          ->setValues($dates)
          ->execute();
        $this->logger->info('Re-asserted dispatched dates on membership @id (end_date @end)', [
          '@id' => $line['entity_id'],
          '@end' => $dates['end_date'],
        ]);
      }
    }
    catch (\CRM_Core_Exception $e) {
      $this->logger->error('Error re-asserting membership dates on contribution @cid: @error', [
        '@cid' => $contribution_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Resolves membership dates according to the configured date mode.
   *
   * @return array
   *   join_date / start_date / end_date; NULL values are omitted by callers.
   */
  protected function resolveMembershipDates(OrderInterface $order, array $directive, array $membership_type, ?array $existing_membership, bool $is_renewal): array {
    $date_mode = $this->configFactory->get('commerce_civicrm.settings')->get('membership.date_mode');
    if ($date_mode !== 'dispatch') {
      // Let CiviCRM compute the end date from the membership type; on renewal
      // pass no dates at all so the renewal logic extends the membership.
      if ($is_renewal) {
        return [];
      }
      $today = (new \DateTimeImmutable())->format('Y-m-d');
      return ['join_date' => $today, 'start_date' => $today];
    }

    $event = new MembershipDatesEvent($order, $directive, $membership_type, $existing_membership, $is_renewal);
    $this->eventDispatcher->dispatch($event, CommerceCivicrmEvents::MEMBERSHIP_DATES);
    return $event->getDates();
  }

  /**
   * Scales directive amounts proportionally so they sum to a target total.
   *
   * @param array $directives
   *   The financial directives.
   * @param string $total
   *   The target total (decimal string).
   *
   * @return array
   *   The directives with adjusted amounts.
   */
  protected function scaleDirectiveAmounts(array $directives, string $total): array {
    $weights = [];
    foreach ($directives as $key => $directive) {
      $weights[$key] = $directive['amount'] ?? '0';
    }
    $amounts = AmountSplitter::splitProportionally($total, $weights);
    foreach ($amounts as $key => $amount) {
      $directives[$key]['amount'] = $amount;
      $directives[$key]['unit_price'] = bcdiv($amount, (string) max(1, (int) ($directives[$key]['quantity'] ?? 1)), 2);
    }
    return $directives;
  }

  /**
   * Whether the order counts as paid for contribution status purposes.
   *
   * Paid: the order is in one of the states order.paid_states names, or its
   * balance is zero or below.
   */
  protected function isOrderPaid(OrderInterface $order): bool {
    $paid_states = $this->configFactory->get('commerce_civicrm.settings')->get('order.paid_states') ?: [];
    if (in_array($order->getState()->getId(), $paid_states, TRUE)) {
      return TRUE;
    }
    $balance = $order->getBalance();
    return $balance !== NULL && ($balance->isZero() || $balance->isNegative());
  }

  /**
   * Gets the entity references of a contribution's line items.
   *
   * @param int $contribution_id
   *   The contribution ID.
   *
   * @return array
   *   List of ['entity_table' => ..., 'entity_id' => ...] rows, excluding
   *   the contribution's own line items.
   */
  public function getContributionLineEntities(int $contribution_id): array {
    try {
      $result = \Civi\Api4\LineItem::get(FALSE)
        ->addSelect('entity_table', 'entity_id')
        ->addWhere('contribution_id', '=', $contribution_id)
        ->execute();

      $lines = [];
      foreach ($result as $row) {
        if (!empty($row['entity_table']) && $row['entity_table'] !== 'civicrm_contribution') {
          $lines[] = ['entity_table' => $row['entity_table'], 'entity_id' => $row['entity_id']];
        }
      }
      return $lines;
    }
    catch (\CRM_Core_Exception $e) {
      $this->logger->error('Error loading line items of contribution @cid: @error', [
        '@cid' => $contribution_id,
        '@error' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Gets CiviCRM settings from a product's field_civicrm value.
   *
   * Expected JSON shape (type references may be names or numeric IDs):
   * @code
   * {"enabled": true, "entity": "membership",
   *  "membership_type": "...", "financial_type": "..."}
   * {"enabled": true, "entity": "contribution", "financial_type": "..."}
   * {"enabled": true, "entity": "event", "event_id": 3,
   *  "participant_role_id": 1}
   * {"enabled": true, "entity": "mailing", "group": "...",
   *  "mailing_preferences": {...}}
   * @endcode
   *
   * @param \Drupal\commerce_product\Entity\ProductInterface $product
   *   The product entity.
   *
   * @return array
   *   The settings with defaults applied.
   */
  public function getCivicrmProductSettings(ProductInterface $product): array {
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

    if (!$product->hasField('field_civicrm') || $product->get('field_civicrm')->isEmpty()) {
      return $defaults;
    }

    $settings = json_decode($product->get('field_civicrm')->value ?? '', TRUE);
    if (!is_array($settings)) {
      return $defaults;
    }

    return array_merge($defaults, $settings);
  }

}
