<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Service\AccountProvisioning;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the username and the return path of a WS user account made for a person.
 */
#[CoversClass(AccountProvisioning::class)]
#[Group('commerce_civicrm')]
class AccountProvisioningTest extends TestCase {

  /**
   * @legacy-covers ::nameFromEmail
   */
  #[DataProvider('nameFromEmailProvider')]
  public function testNameFromEmail(string $email, string $expected): void {
    $name = AccountProvisioning::nameFromEmail($email);
    $this->assertSame($expected, $name);
    $this->assertStringNotContainsString('@', $name);
    $this->assertLessThanOrEqual(50, strlen($name));
  }

  public static function nameFromEmailProvider(): array {
    return [
      'the local part' => ['first.last@example.com', 'first.last'],
      'the characters Drupal always allows kept' => ["o'neil+news_1-a@example.com", "o'neil+news_1-a"],
      'other characters dropped' => ['név szám@example.com', 'nvszm'],
      'nothing left: a fallback' => ['@example.com', 'customer'],
      'cut to 50 characters' => [str_repeat('a', 70) . '@example.com', str_repeat('a', 50)],
    ];
  }

  /**
   * @legacy-covers ::localPath
   */
  #[DataProvider('localPathProvider')]
  public function testLocalPath(?string $path, ?string $expected): void {
    $this->assertSame($expected, AccountProvisioning::localPath($path));
  }

  public static function localPathProvider(): array {
    return [
      'a local path with a query' => ['/oauth/authorize?client_id=1&state=x', '/oauth/authorize?client_id=1&state=x'],
      'a checkout step' => ['/checkout/12/login', '/checkout/12/login'],
      'an external URL' => ['https://example.com/', NULL],
      'a protocol-relative URL' => ['//example.com/', NULL],
      'a relative path' => ['checkout/12', NULL],
      'nothing' => [NULL, NULL],
    ];
  }

}
