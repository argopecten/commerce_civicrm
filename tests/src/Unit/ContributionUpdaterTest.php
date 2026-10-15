<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\CivicrmHelper;
use Drupal\commerce_civicrm\Service\ContributionUpdater;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the order of lookup of the CiviCRM payment instrument.
 */
#[CoversClass(ContributionUpdater::class)]
#[Group('commerce_civicrm')]
class ContributionUpdaterTest extends TestCase {

  /**
   * The CiviCRM payment instruments: name => [value, is_active].
   */
  protected const INSTRUMENTS = [
    'Mapped by gateway' => [11, TRUE],
    'Mapped by plugin' => [12, TRUE],
    'barion' => [13, TRUE],
    'utanvet' => [14, FALSE],
    'Default' => [15, TRUE],
  ];

  /**
   * Builds an updater with mocked settings and CiviCRM payment instruments.
   */
  protected function buildUpdater(array $map): ContributionUpdater {
    $settings = [
      'contribution.payment_instrument_map' => $map,
      'contribution.payment_instrument_default' => 'Default',
    ];
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(
      static fn (string $key) => $settings[$key] ?? NULL
    );
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->with('commerce_civicrm.settings')->willReturn($config);

    // Like CivicrmHelper::getOptionValue(): by name, whether active or not.
    $helper = $this->createMock(CivicrmHelper::class);
    $helper->method('getOptionValue')->willReturnCallback(
      static fn (string $group, string $name) => $group === 'payment_instrument' ? (self::INSTRUMENTS[$name][0] ?? NULL) : NULL
    );

    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));

    return new ContributionUpdater(
      $this->createMock(EntityTypeManagerInterface::class),
      $logger_factory,
      $helper,
      $config_factory,
    );
  }

  /**
   * Builds a payment through a gateway.
   */
  protected function buildPayment(string $gateway_id, string $plugin_id): PaymentInterface {
    $gateway = $this->createMock(PaymentGatewayInterface::class);
    $gateway->method('id')->willReturn($gateway_id);
    $gateway->method('getPluginId')->willReturn($plugin_id);

    $payment = $this->createMock(PaymentInterface::class);
    $payment->method('getPaymentGateway')->willReturn($gateway);

    return $payment;
  }

  /**
   * @legacy-covers ::getPaymentInstrumentId
   */
  #[DataProvider('providerLookup')]
  public function testGetPaymentInstrumentId(array $map, string $gateway_id, string $plugin_id, int $expected): void {
    $updater = $this->buildUpdater($map);
    $this->assertSame($expected, $updater->getPaymentInstrumentId($this->buildPayment($gateway_id, $plugin_id)));
  }

  /**
   * Data provider for testGetPaymentInstrumentId().
   */
  public static function providerLookup(): array {
    return [
      'found in the map by the gateway machine name' => [
        ['barion' => 'Mapped by gateway', 'magyar_hang_barion' => 'Mapped by plugin'],
        'barion', 'magyar_hang_barion', 11,
      ],
      'found in the map by the plugin id' => [
        ['magyar_hang_barion' => 'Mapped by plugin'],
        'barion', 'magyar_hang_barion', 12,
      ],
      'found by the gateway machine name' => [
        [], 'barion', 'magyar_hang_barion', 13,
      ],
      'found by the machine name although the instrument is inactive' => [
        [], 'utanvet', 'manual', 14,
      ],
      'the default' => [
        [], 'csekk', 'manual', 15,
      ],
    ];
  }

}
