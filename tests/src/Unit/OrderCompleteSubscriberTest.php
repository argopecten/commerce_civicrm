<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\EventSubscriber\OrderCompleteSubscriber;
use Drupal\commerce_civicrm\Service\OrderCivicrmUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Drupal\state_machine\Plugin\Workflow\WorkflowInterface;
use Drupal\state_machine\Plugin\Workflow\WorkflowState;
use Drupal\state_machine\Plugin\Workflow\WorkflowTransition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the transition routing of the order subscriber.
 */
#[CoversClass(OrderCompleteSubscriber::class)]
#[Group('commerce_civicrm')]
class OrderCompleteSubscriberTest extends TestCase {

  /**
   * Builds a subscriber with mocked config and a spying updater.
   */
  protected function buildSubscriber(array $settings, &$calls): OrderCompleteSubscriber {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(
      static fn (string $key) => $settings[$key] ?? NULL
    );
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->with('commerce_civicrm.settings')->willReturn($config);

    $updater = $this->createMock(OrderCivicrmUpdater::class);
    $updater->method('processOrder')->willReturnCallback(
      static function () use (&$calls) {
        $calls[] = 'create';
        return [];
      }
    );
    $updater->method('processCancellation')->willReturnCallback(
      static function () use (&$calls) {
        $calls[] = 'cancel';
        return [];
      }
    );
    $updater->method('recordTransition')->willReturnCallback(
      static function (OrderInterface $order, string $transition_id) use (&$calls) {
        $calls[] = 'record ' . $transition_id;
        return NULL;
      }
    );

    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));

    return new OrderCompleteSubscriber($logger_factory, $updater, $config_factory);
  }

  /**
   * Builds a workflow transition event for an order.
   */
  protected function buildEvent(string $transition_id, string $workflow_id, string $from = 'a', string $to = 'b'): WorkflowTransitionEvent {
    $order = $this->createMock(OrderInterface::class);
    $order->method('getEntityTypeId')->willReturn('commerce_order');
    $order->method('id')->willReturn('42');

    $from_state = new WorkflowState($from, $from);
    $to_state = new WorkflowState($to, $to);
    $transition = new WorkflowTransition($transition_id, $transition_id, [$from_state], $to_state);

    $workflow = $this->createMock(WorkflowInterface::class);
    $workflow->method('getId')->willReturn($workflow_id);
    $workflow->method('getState')->willReturnCallback(
      static fn (string $id) => $id === $from ? $from_state : $to_state
    );

    $event = $this->createMock(WorkflowTransitionEvent::class);
    $event->method('getEntity')->willReturn($order);
    $event->method('getWorkflow')->willReturn($workflow);
    $event->method('getTransition')->willReturn($transition);
    $event->method('getFromState')->willReturn($from_state);
    $event->method('getToState')->willReturn($to_state);

    return $event;
  }

  /**
   * @legacy-covers ::getSubscribedEvents
   */
  public function testSubscribedEvents(): void {
    $this->assertSame(['commerce_order.post_transition' => ['onTransition', -50]], OrderCompleteSubscriber::getSubscribedEvents());
  }

  /**
   * @legacy-covers ::onTransition
   */
  public function testOtherEntityIsIgnored(): void {
    $calls = [];
    $subscriber = $this->buildSubscriber(['order.create_transitions' => ['place']], $calls);
    $entity = $this->createMock(OrderInterface::class);
    $entity->method('getEntityTypeId')->willReturn('commerce_shipment');
    $event = $this->createMock(WorkflowTransitionEvent::class);
    $event->method('getEntity')->willReturn($entity);

    $subscriber->onTransition($event);
    $this->assertSame([], $calls);
  }

  /**
   * @legacy-covers ::onTransition
   */
  public function testConfiguredCreateTransitionTriggersProcessing(): void {
    $calls = [];
    $subscriber = $this->buildSubscriber([
      'order.create_transitions' => ['paid', 'completed'],
      'order.cancel_transitions' => ['cancel'],
      'order.workflows' => [],
    ], $calls);

    $subscriber->onTransition($this->buildEvent('completed', 'magyar_hang_workflow'));
    $this->assertSame(['create'], $calls);
  }

  /**
   * @legacy-covers ::onTransition
   */
  public function testUnconfiguredTransitionIsIgnored(): void {
    $calls = [];
    $subscriber = $this->buildSubscriber([
      'order.create_transitions' => ['place'],
      'order.cancel_transitions' => ['cancel'],
      'order.workflows' => [],
    ], $calls);

    $subscriber->onTransition($this->buildEvent('fulfill', 'order_default'));
    $this->assertSame([], $calls);
  }

  /**
   * @legacy-covers ::onTransition
   */
  public function testCancelTransitionTriggersCancellation(): void {
    $calls = [];
    $subscriber = $this->buildSubscriber([
      'order.create_transitions' => ['place'],
      'order.cancel_transitions' => ['cancel'],
      'order.workflows' => [],
    ], $calls);

    $subscriber->onTransition($this->buildEvent('cancel', 'order_default', 'pending', 'canceled'));
    $this->assertSame(['cancel'], $calls);
  }

  /**
   * @legacy-covers ::onTransition
   */
  public function testWorkflowAllowlistFiltersOtherWorkflows(): void {
    $calls = [];
    $subscriber = $this->buildSubscriber([
      'order.create_transitions' => ['paid'],
      'order.cancel_transitions' => ['cancel'],
      'order.workflows' => ['magyar_hang_workflow'],
    ], $calls);

    $subscriber->onTransition($this->buildEvent('paid', 'order_default'));
    $this->assertSame([], $calls);

    $subscriber->onTransition($this->buildEvent('paid', 'magyar_hang_workflow'));
    $this->assertSame(['create'], $calls);
  }

  /**
   * Every transition of both workflows, routed by crm5's settings.
   *
   * @legacy-covers ::onTransition
   */
  #[DataProvider('transitionProvider')]
  public function testTransitionRouting(string $workflow, string $transition, string $from, string $to, array $expected): void {
    $calls = [];
    $subscriber = $this->buildSubscriber([
      'order.create_transitions' => ['paid', 'completed'],
      'order.cancel_transitions' => ['cancel'],
      'order.record_transitions' => ['place', 'paid', 'setup_delivery', 'waiting_to_shipment', 'shipped', 'deliver', 'completed', 'cancel'],
      'order.workflows' => [],
    ], $calls);

    $subscriber->onTransition($this->buildEvent($transition, $workflow, $from, $to));
    $this->assertSame($expected, $calls);
  }

  public static function transitionProvider(): array {
    return [
      'place' => ['magyar_hang_workflow', 'place', 'draft', 'pending', ['record place']],
      'paid' => ['magyar_hang_workflow', 'paid', 'pending', 'paid', ['create', 'record paid']],
      'setup_delivery' => ['magyar_hang_workflow', 'setup_delivery', 'paid', 'delivery_setup', ['record setup_delivery']],
      'waiting_to_shipment' => ['magyar_hang_workflow', 'waiting_to_shipment', 'paid', 'waiting_to_shipment', ['record waiting_to_shipment']],
      'shipped' => ['magyar_hang_workflow', 'shipped', 'waiting_to_shipment', 'shipped', ['record shipped']],
      'deliver' => ['magyar_hang_workflow', 'deliver', 'shipped', 'delivered', ['record deliver']],
      'completed' => ['magyar_hang_workflow', 'completed', 'delivered', 'completed', ['create', 'record completed']],
      'cancel' => ['magyar_hang_workflow', 'cancel', 'paid', 'canceled', ['cancel', 'record cancel']],
      'cancel from draft' => ['magyar_hang_workflow', 'cancel', 'draft', 'canceled', ['cancel', 'record cancel']],
      'subscription place' => ['magyar_hang_subscription_workflow', 'place', 'draft', 'pending', ['record place']],
      'subscription paid' => ['magyar_hang_subscription_workflow', 'paid', 'pending', 'paid', ['create', 'record paid']],
      'subscription setup_delivery' => ['magyar_hang_subscription_workflow', 'setup_delivery', 'paid', 'delivery_setup', ['record setup_delivery']],
      'subscription completed' => ['magyar_hang_subscription_workflow', 'completed', 'delivery_setup', 'completed', ['create', 'record completed']],
      'subscription cancel' => ['magyar_hang_subscription_workflow', 'cancel', 'completed', 'canceled', ['cancel', 'record cancel']],
    ];
  }

  /**
   * A transition order.record_transitions does not name is not recorded.
   *
   * @legacy-covers ::onTransition
   */
  public function testUnrecordedTransitionIsNotRecorded(): void {
    $calls = [];
    $subscriber = $this->buildSubscriber([
      'order.create_transitions' => ['paid'],
      'order.cancel_transitions' => ['cancel'],
      'order.workflows' => [],
    ], $calls);

    $subscriber->onTransition($this->buildEvent('paid', 'magyar_hang_workflow', 'pending', 'paid'));
    $this->assertSame(['create'], $calls);
  }

}
