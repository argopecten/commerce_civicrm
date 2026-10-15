<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\ContributionUpdater;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeAction;
use Drupal\Tests\commerce_civicrm\Unit\Fake\FakeCivicrm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the contribution lookups and cancellation of an order in CiviCRM.
 */
#[CoversClass(ContributionUpdater::class)]
#[Group('commerce_civicrm')]
#[RunTestsInSeparateProcesses]
class ContributionUpdaterCivicrmTest extends CivicrmUnitTestBase {

  /**
   * Builds the updater.
   */
  protected function buildUpdater(?CivicrmHelper $helper = NULL, ?EntityTypeManagerInterface $entity_type_manager = NULL, array $settings = []): ContributionUpdater {
    return new ContributionUpdater(
      $entity_type_manager ?? $this->createMock(EntityTypeManagerInterface::class),
      $this->loggerFactory(),
      $helper ?? $this->civicrmHelper(),
      $this->settings($settings),
    );
  }

  /**
   * Builds an order.
   */
  protected function order(): OrderInterface {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn('42');
    return $order;
  }

  /**
   * Builds a payment.
   */
  protected function payment(?string $remote_id): PaymentInterface {
    $payment = $this->createMock(PaymentInterface::class);
    $payment->method('id')->willReturn('17');
    $payment->method('getRemoteId')->willReturn($remote_id);
    return $payment;
  }

  /**
   * @legacy-covers ::findExistingContributionForOrder
   */
  public function testFindExistingContributionByCustomField(): void {
    FakeCivicrm::on('Contribution', 'get', [['id' => '300']]);
    $this->assertSame(300, $this->buildUpdater()->findExistingContributionForOrder($this->order()));
    $call = FakeCivicrm::calls('Contribution', 'get')[0];
    $this->assertSame([['Commerce_Order.commerce_order_id', '=', 42]], $call->where());
    $this->assertSame([['id', 'ASC']], $call->argumentsOf('addOrderBy'));
  }

  /**
   * @legacy-covers ::findExistingContributionForOrder
   */
  public function testFindExistingContributionBySource(): void {
    FakeCivicrm::on('Contribution', 'get', static fn (FakeAction $call): array => $call->whereValue('source') === 'Commerce Order #42' ? [['id' => 301]] : []);

    $this->assertSame(301, $this->buildUpdater()->findExistingContributionForOrder($this->order()));
    $update = FakeCivicrm::calls('Contribution', 'update')[0];
    $this->assertSame(301, $update->whereValue('id'));
    $this->assertSame(['Commerce_Order.commerce_order_id' => 42], $update->values());
    $this->assertSame(['Found contribution 301 via source fallback for order 42 — backfilling custom field'], $this->logger->messages('info'));
  }

  /**
   * @legacy-covers ::findExistingContributionForOrder
   */
  public function testFindExistingContributionBySourceBackfillRefused(): void {
    FakeCivicrm::on('Contribution', 'get', static fn (FakeAction $call): array => $call->whereValue('source') ? [['id' => 301]] : []);
    FakeCivicrm::on('Contribution', 'update', new \CRM_Core_Exception('refused'));

    $this->assertSame(301, $this->buildUpdater()->findExistingContributionForOrder($this->order()));
    $this->assertSame(['Could not backfill custom field on contribution 301: refused'], $this->logger->messages('warning'));
  }

  /**
   * @legacy-covers ::findExistingContributionForOrder
   */
  public function testFindExistingContributionNone(): void {
    $updater = $this->buildUpdater();
    $this->assertNull($updater->findExistingContributionForOrder($this->order()));
    $this->assertCount(2, FakeCivicrm::calls('Contribution', 'get'));

    $this->assertNull($this->buildUpdater($this->civicrmHelper(FALSE))->findExistingContributionForOrder($this->order()));
    $this->assertCount(2, FakeCivicrm::$actions);

    FakeCivicrm::on('Contribution', 'get', new \CRM_Core_Exception('refused'));
    $this->assertNull($updater->findExistingContributionForOrder($this->order()));
    $this->assertSame(['Error finding existing CiviCRM contribution: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::findAllContributionsForOrder
   */
  public function testFindAllContributionsForOrder(): void {
    FakeCivicrm::on('Contribution', 'get', [['id' => '300'], ['id' => '310']]);
    $updater = $this->buildUpdater();
    $this->assertSame([300, 310], $updater->findAllContributionsForOrder($this->order()));
    $this->assertSame([['Commerce_Order.commerce_order_id', '=', 42]], FakeCivicrm::calls('Contribution', 'get')[0]->where());

    $this->assertSame([], $this->buildUpdater($this->civicrmHelper(FALSE))->findAllContributionsForOrder($this->order()));

    FakeCivicrm::on('Contribution', 'get', new \CRM_Core_Exception('refused'));
    $this->assertSame([], $updater->findAllContributionsForOrder($this->order()));
    $this->assertSame(['Error finding contributions for order 42: refused'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::findContributionForPayment
   */
  public function testFindContributionForPayment(): void {
    $updater = $this->buildUpdater();

    FakeCivicrm::on('Contribution', 'get', static fn (FakeAction $call): array => $call->whereValue('Commerce_Order.commerce_payment_id') === 17 ? [['id' => 320]] : []);
    $this->assertSame(320, $updater->findContributionForPayment($this->payment('trx-1')));

    FakeCivicrm::on('Contribution', 'get', static fn (FakeAction $call): array => $call->whereValue('trxn_id') === 'trx-1' ? [['id' => 321]] : []);
    $this->assertSame(321, $updater->findContributionForPayment($this->payment('trx-1')));

    // Neither by the payment nor by the remote id.
    $this->assertNull($updater->findContributionForPayment($this->payment('trx-2')));
    // No remote id: the second lookup is not made.
    $before = count(FakeCivicrm::$actions);
    $this->assertNull($updater->findContributionForPayment($this->payment(NULL)));
    $this->assertCount($before + 1, FakeCivicrm::$actions);
  }

  /**
   * @legacy-covers ::findContributionForPayment
   */
  public function testFindContributionForPaymentWithoutCivicrmOrOnError(): void {
    $this->assertNull($this->buildUpdater($this->civicrmHelper(FALSE))->findContributionForPayment($this->payment('trx-1')));
    $this->assertSame([], FakeCivicrm::$actions);

    FakeCivicrm::on('Contribution', 'get', new \CRM_Core_Exception('refused'));
    $this->assertNull($this->buildUpdater()->findContributionForPayment($this->payment('trx-1')));
    $this->assertSame(['Error finding contribution for payment 17: refused'], $this->logger->messages('error'));
  }

  /**
   * Builds an entity type manager whose payment query finds the given ids.
   */
  protected function paymentStorage(array|\Exception $ids, ?PaymentInterface $payment = NULL): EntityTypeManagerInterface {
    $query = $this->createMock(QueryInterface::class);
    foreach (['accessCheck', 'condition', 'sort', 'range'] as $method) {
      $query->method($method)->willReturnSelf();
    }
    if ($ids instanceof \Exception) {
      $query->method('execute')->willThrowException($ids);
    }
    else {
      $query->method('execute')->willReturn($ids);
    }
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('load')->willReturnCallback(static fn ($id) => $id === 55 ? $payment : NULL);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('commerce_payment')->willReturn($storage);
    return $entity_type_manager;
  }

  /**
   * @legacy-covers ::getLatestCompletedPayment
   */
  public function testGetLatestCompletedPayment(): void {
    $payment = $this->payment(NULL);
    $this->assertSame($payment, $this->buildUpdater(NULL, $this->paymentStorage([55 => 55], $payment))->getLatestCompletedPayment($this->order()));
    $this->assertNull($this->buildUpdater(NULL, $this->paymentStorage([]))->getLatestCompletedPayment($this->order()));

    $this->assertNull($this->buildUpdater(NULL, $this->paymentStorage(new \RuntimeException('no table')))->getLatestCompletedPayment($this->order()));
    $this->assertSame(['Error loading payments of order 42: no table'], $this->logger->messages('error'));
  }

  /**
   * @legacy-covers ::getPaymentInstrumentId
   */
  public function testGetPaymentInstrumentIdWithoutGateway(): void {
    $helper = $this->createMock(CivicrmHelper::class);
    $helper->method('getOptionValue')->willReturnCallback(static fn (string $group, string $name): ?int => $name === 'Default' ? 15 : NULL);
    $payment = $this->createMock(PaymentInterface::class);
    $payment->method('getPaymentGateway')->willReturn(NULL);

    $this->assertSame(15, $this->buildUpdater($helper, NULL, ['contribution' => ['payment_instrument_default' => 'Default']])->getPaymentInstrumentId($payment));
    $this->assertNull($this->buildUpdater($helper, NULL, ['contribution' => ['payment_instrument_default' => '']])->getPaymentInstrumentId($payment));
  }

  /**
   * @legacy-covers ::cancelContributionsFromOrder
   */
  public function testCancelContributionsFromOrder(): void {
    FakeCivicrm::on('Contribution', 'get', [['id' => 300], ['id' => 310]]);
    FakeCivicrm::on('Contribution', 'update', static fn (FakeAction $call): array => $call->whereValue('id') === 310 ? throw new \CRM_Core_Exception('refused') : [['id' => 300]]);

    $this->assertSame([300], $this->buildUpdater()->cancelContributionsFromOrder($this->order()));
    $this->assertSame(['contribution_status_id:name' => 'Cancelled'], FakeCivicrm::calls('Contribution', 'update')[0]->values());
    $this->assertSame(['Cancelled CiviCRM contribution 300 for order 42'], $this->logger->messages('info'));
    $this->assertSame(['Error cancelling contribution 310 for order 42: refused'], $this->logger->messages('error'));

    $this->assertSame([], $this->buildUpdater($this->civicrmHelper(FALSE))->cancelContributionsFromOrder($this->order()));
  }

}
