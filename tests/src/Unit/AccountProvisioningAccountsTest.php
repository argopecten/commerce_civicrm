<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\AccountProvisioning;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\Tests\commerce_civicrm\Unit\Fake\RecordingLogger;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the WS user accounts made for a person CiviCRM knows by e-mail.
 */
#[CoversClass(AccountProvisioning::class)]
#[Group('commerce_civicrm')]
class AccountProvisioningAccountsTest extends TestCase {

  /**
   * The commerce_civicrm log channel.
   */
  protected RecordingLogger $logger;

  /**
   * The user data written: [module, uid, key, value]; NULL value: deleted.
   */
  protected array $userDataWritten = [];

  /**
   * The values the user storage created an account with.
   */
  protected array $created = [];

  /**
   * Builds the service over existing user accounts.
   *
   * @param array $accounts
   *   The accounts' mail and name values, each as ['mail' => ..., 'name' => ...].
   * @param array $holders
   *   What ContactSync::knownEmailHolders() returns.
   * @param mixed $stored_return
   *   The return path user data holds.
   * @param \Exception|null $save_failure
   *   What saving a new account throws.
   */
  protected function buildService(array $accounts = [], array $holders = [], mixed $stored_return = NULL, ?\Exception $save_failure = NULL): AccountProvisioning {
    $this->logger = new RecordingLogger();
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturnCallback(function () use ($accounts) {
      $conditions = [];
      $query = $this->createMock(QueryInterface::class);
      $query->method('accessCheck')->willReturnSelf();
      $query->method('count')->willReturnSelf();
      $query->method('condition')->willReturnCallback(static function (string $field, $value) use (&$conditions, $query) {
        $conditions[$field] = $value;
        return $query;
      });
      $query->method('execute')->willReturnCallback(static function () use (&$conditions, $accounts): int {
        return count(array_filter($accounts, static function (array $account) use ($conditions): bool {
          foreach ($conditions as $field => $value) {
            if (($account[$field] ?? NULL) !== $value) {
              return FALSE;
            }
          }
          return TRUE;
        }));
      });
      return $query;
    });
    $storage->method('create')->willReturnCallback(function (array $values) use ($save_failure) {
      $this->created = $values;
      $account = $this->createMock(UserInterface::class);
      $account->method('id')->willReturn('31');
      if ($save_failure) {
        $account->method('save')->willThrowException($save_failure);
      }
      return $account;
    });
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('user')->willReturn($storage);

    $sync = $this->createMock(ContactSync::class);
    $sync->method('knownEmailHolders')->willReturn($holders + ['live' => [], 'primary_billing' => [], 'live_with_account' => [], 'archived' => []]);

    $passwords = $this->createMock(PasswordGeneratorInterface::class);
    $passwords->method('generate')->with(32)->willReturn('generated-password');

    $user_data = $this->createMock(UserDataInterface::class);
    $user_data->method('get')->willReturn($stored_return);
    $user_data->method('set')->willReturnCallback(function (string $module, int $uid, string $key, $value): void {
      $this->userDataWritten[] = [$module, $uid, $key, $value];
    });
    $user_data->method('delete')->willReturnCallback(function (string $module, int $uid, string $key): void {
      $this->userDataWritten[] = [$module, $uid, $key, NULL];
    });

    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('hu');
    $language_manager = $this->createMock(LanguageManagerInterface::class);
    $language_manager->method('getCurrentLanguage')->willReturn($language);

    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->with('commerce_civicrm')->willReturn($this->logger);

    return new AccountProvisioning($entity_type_manager, $sync, $passwords, $user_data, $language_manager, $logger_factory);
  }

  /**
   * @legacy-covers ::accountExists
   */
  #[DataProvider('accountExistsProvider')]
  public function testAccountExists(string $identifier, bool $mail_only, bool $expected): void {
    $accounts = [['mail' => 'anna@example.com', 'name' => 'anna']];
    $this->assertSame($expected, $this->buildService($accounts)->accountExists($identifier, $mail_only));
  }

  public static function accountExistsProvider(): array {
    return [
      'by e-mail' => [' anna@example.com ', FALSE, TRUE],
      'by username' => ['anna', FALSE, TRUE],
      'by username, e-mail only asked' => ['anna', TRUE, FALSE],
      'nobody' => ['eva@example.com', FALSE, FALSE],
      'nothing typed' => [' ', FALSE, FALSE],
    ];
  }

  /**
   * @legacy-covers ::crmKnows
   */
  public function testCrmKnows(): void {
    $this->assertSame(AccountProvisioning::KNOWN_CONTACT, $this->buildService([], ['live' => [5], 'live_with_account' => [6]])->crmKnows('anna@example.com'));
    $this->assertSame(AccountProvisioning::KNOWN_ACCOUNT, $this->buildService([], ['live_with_account' => [6]])->crmKnows('anna@example.com'));
    $this->assertSame('', $this->buildService([], ['archived' => [7]])->crmKnows('anna@example.com'));
  }

  /**
   * @legacy-covers ::createAccount
   * @legacy-covers ::uniqueName
   */
  public function testCreateAccount(): void {
    $service = $this->buildService([['name' => 'anna'], ['name' => 'anna_2']]);
    $account = $service->createAccount(' Anna@example.com ', '/checkout/12/login');

    $this->assertSame('31', $account->id());
    $this->assertSame([
      'mail' => 'Anna@example.com',
      'init' => 'Anna@example.com',
      'name' => 'Anna',
      'pass' => 'generated-password',
      'status' => 1,
      'langcode' => 'hu',
      'preferred_langcode' => 'hu',
    ], $this->created);
    $this->assertSame([['commerce_civicrm', 31, AccountProvisioning::RETURN_KEY, '/checkout/12/login']], $this->userDataWritten);
  }

  /**
   * @legacy-covers ::uniqueName
   */
  public function testCreateAccountTakenName(): void {
    $this->buildService([['name' => 'anna'], ['name' => 'anna_2']])->createAccount('anna@example.com', 'https://example.com/');
    $this->assertSame('anna_3', $this->created['name']);
    // An external return path is not kept.
    $this->assertSame([], $this->userDataWritten);
  }

  /**
   * @legacy-covers ::createAccount
   */
  public function testCreateAccountFails(): void {
    $this->assertNull($this->buildService([], [], NULL, new \RuntimeException('duplicate'))->createAccount('anna@example.com', '/checkout/12/login'));
    $this->assertSame(['Creating the WS user account of anna@example.com failed: duplicate'], $this->logger->messages('error'));
    $this->assertSame([], $this->userDataWritten);
  }

  /**
   * @legacy-covers ::takeReturn
   */
  #[DataProvider('takeReturnProvider')]
  public function testTakeReturn(mixed $stored, ?string $expected, bool $deleted): void {
    $account = $this->createMock(UserInterface::class);
    $account->method('id')->willReturn('31');
    $this->assertSame($expected, $this->buildService([], [], $stored)->takeReturn($account));
    $this->assertSame($deleted ? [['commerce_civicrm', 31, AccountProvisioning::RETURN_KEY, NULL]] : [], $this->userDataWritten);
  }

  public static function takeReturnProvider(): array {
    return [
      'a local path, taken once' => ['/oauth/authorize?client_id=1', '/oauth/authorize?client_id=1', TRUE],
      'an external URL dropped' => ['https://example.com/', NULL, TRUE],
      'not a string dropped' => [['/checkout'], NULL, TRUE],
      'nothing kept' => [NULL, NULL, FALSE],
    ];
  }

}
