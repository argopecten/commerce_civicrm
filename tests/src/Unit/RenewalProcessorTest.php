<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\CommerceCivicrmEvents;
use Drupal\commerce_civicrm\Event\RenewalRecordedEvent;
use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\ContributionUpdater;
use Drupal\commerce_civicrm\Service\OrderCivicrmUpdater;
use Drupal\commerce_civicrm\Service\RenewalProcessor;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_price\Price;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests the recording of a renewal payment as a new contribution.
 */
#[CoversClass(RenewalProcessor::class)]
#[Group('commerce_civicrm')]
class RenewalProcessorTest extends TestCase {

  /**
   * The commerce_civicrm log channel.
   */
  protected RecordingLogger $logger;

  /**
   * What createCiviOrder() was called with.
   */
  protected array $created = [];

  /**
   * The RENEWAL_RECORDED events dispatched.
   */
  protected array $dispatched = [];

  /**
   * Builds the processor.
   *
   * @param array $state
   *   'ready', 'contact', 'initial', 'existing', 'directives', 'records'.
   */
  protected function buildProcessor(array $state): RenewalProcessor {
    $state += [
      'ready' => TRUE,
      'contact' => 5,
      'initial' => 300,
      'existing' => NULL,
      'directives' => [['type' => 'membership', 'amount' => '10.00'], ['type' => 'mailing']],
      'records' => ['contributions' => [310], 'memberships' => [9]],
    ];
    $this->logger = new RecordingLogger();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->with('commerce_civicrm')->willReturn($this->logger);

    $helper = $this->createMock(CivicrmHelper::class);
    $helper->method('isReadyForOperations')->willReturn($state['ready']);

    $updater = $this->createMock(OrderCivicrmUpdater::class);
    $updater->method('resolveContactId')->willReturn($state['contact']);
    $updater->method('buildOrderDirectives')->willReturn($state['directives']);
    $updater->method('createCiviOrder')->willReturnCallback(function (...$arguments) use ($state): array {
      $this->created[] = $arguments;
      return $state['records'];
    });

    $contributions = $this->createMock(ContributionUpdater::class);
    $contributions->method('findExistingContributionForOrder')->willReturn($state['initial']);
    $contributions->method('findContributionForPayment')->willReturn($state['existing']);

    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(CommerceCivicrmEvents::RENEWAL_RECORDED, function (RenewalRecordedEvent $event): void {
      $this->dispatched[] = $event;
    });

    return new RenewalProcessor($logger_factory, $helper, $updater, $contributions, $dispatcher);
  }

  /**
   * An order.
   */
  protected function order(): OrderInterface {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn('42');
    return $order;
  }

  /**
   * A payment in a state.
   */
  protected function payment(string $state = 'completed', ?Price $amount = NULL): PaymentInterface {
    $state_item = $this->createMock(StateItemInterface::class);
    $state_item->method('getId')->willReturn($state);
    $payment = $this->createMock(PaymentInterface::class);
    $payment->method('id')->willReturn('17');
    $payment->method('getState')->willReturn($state_item);
    $payment->method('getAmount')->willReturn($amount ?? new Price('12.50', 'EUR'));
    return $payment;
  }

  /**
   * @legacy-covers ::recordRenewalPayment
   */
  public function testRecordRenewalPayment(): void {
    $order = $this->order();
    $payment = $this->payment();
    $result = $this->buildProcessor([])->recordRenewalPayment($order, $payment);

    $this->assertSame(['contribution' => 310, 'memberships' => [9], 'skipped' => FALSE], $result);
    $this->assertSame([[$order, 5, [['type' => 'membership', 'amount' => '10.00']], $payment, ['phase' => 'renewal', 'payment_id' => 17], '12.50']], $this->created);
    $this->assertCount(1, $this->dispatched);
    $this->assertSame(['contributions' => [310], 'memberships' => [9]], $this->dispatched[0]->getRecords());
    $this->assertSame(['Recorded renewal payment 17 for order 42: contribution 310, memberships 9'], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::recordRenewalPayment
   */
  public function testRecordRenewalPaymentWithoutMemberships(): void {
    $result = $this->buildProcessor(['records' => ['contributions' => [310]]])->recordRenewalPayment($this->order(), $this->payment());
    $this->assertSame(['contribution' => 310, 'memberships' => [], 'skipped' => FALSE], $result);
  }

  /**
   * @legacy-covers ::recordRenewalPayment
   */
  #[DataProvider('skippedProvider')]
  public function testSkipped(array $state, string $payment_state, ?int $contribution, string $level, array $messages): void {
    $result = $this->buildProcessor($state)->recordRenewalPayment($this->order(), $this->payment($payment_state));
    $this->assertSame(['contribution' => $contribution, 'memberships' => [], 'skipped' => TRUE], $result);
    $this->assertSame($messages, $level ? $this->logger->messages($level) : $this->logger->records);
    $this->assertSame([], $this->dispatched);
  }

  public static function skippedProvider(): array {
    return [
      'CiviCRM not ready' => [
        ['ready' => FALSE], 'completed', NULL, 'error',
        ['CiviCRM is not available - skipping renewal for order 42, payment 17'],
      ],
      'the payment not completed' => [
        [], 'authorization', NULL, 'warning',
        ['Payment 17 is not completed - not recording renewal'],
      ],
      'no contact' => [
        ['contact' => NULL], 'completed', NULL, '',
        [],
      ],
      'no initial contribution' => [
        ['initial' => NULL], 'completed', NULL, 'info',
        ['No initial contribution for order 42 - payment 17 is not a renewal'],
      ],
      'the payment recorded already' => [
        ['existing' => 310], 'completed', 310, 'info',
        ['Payment 17 already recorded as contribution 310 - skipping'],
      ],
      'the payment of the initial contribution' => [
        ['existing' => 300], 'completed', NULL, 'info',
        ['Payment 17 belongs to the initial contribution 300 - not a renewal'],
      ],
      'no financial directive' => [
        ['directives' => [['type' => 'mailing'], []]], 'completed', NULL, 'info',
        ['Order 42 has no financial directives - nothing to renew'],
      ],
      'no contribution created' => [
        ['records' => []], 'completed', NULL, '',
        [],
      ],
    ];
  }

}
