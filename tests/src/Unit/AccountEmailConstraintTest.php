<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Plugin\Validation\Constraint\AccountEmailConstraint;
use Drupal\commerce_civicrm\Plugin\Validation\Constraint\AccountEmailConstraintValidator;
use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Tests the refusal of an account e-mail another CiviCRM contact holds live.
 */
#[CoversClass(AccountEmailConstraint::class)]
#[CoversClass(AccountEmailConstraintValidator::class)]
#[Group('commerce_civicrm')]
class AccountEmailConstraintTest extends TestCase {

  /**
   * The constraint's message, its own or the one given.
   */
  public function testConstraintMessage(): void {
    $this->assertStringStartsWith('The e-mail address %email belongs to another customer', (new AccountEmailConstraint())->message);
    $this->assertSame('Taken: %email', (new AccountEmailConstraint(message: 'Taken: %email'))->message);
  }

  /**
   * The validator takes its services from the container.
   */
  public function testCreate(): void {
    $sync = $this->createMock(ContactSync::class);
    $sync->method('isWriting')->willReturn(TRUE);
    $container = $this->createMock(ContainerInterface::class);
    $services = [
      'entity_type.manager' => $this->createMock(EntityTypeManagerInterface::class),
      'commerce_civicrm.contact_sync' => $sync,
    ];
    $container->method('get')->willReturnCallback(static fn (string $id) => $services[$id]);
    $validator = AccountEmailConstraintValidator::create($container);
    $this->assertInstanceOf(AccountEmailConstraintValidator::class, $validator);

    // The contact sync it got is the one asked: writing, so no check.
    $context = $this->createMock(ExecutionContextInterface::class);
    $context->expects($this->never())->method('addViolation');
    $validator->initialize($context);
    $validator->validate($this->items($this->account(FALSE), 'new@example.com'), new AccountEmailConstraint());
  }

  /**
   * A user account.
   */
  protected function account(bool $is_new, string $original_email = 'old@example.com'): UserInterface {
    $account = $this->createMock(UserInterface::class);
    $account->method('isNew')->willReturn($is_new);
    $account->method('id')->willReturn('7');
    $account->method('getEmail')->willReturn($original_email);
    return $account;
  }

  /**
   * The mail field of an entity.
   */
  protected function items(object $entity, ?string $email): FieldItemListInterface {
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('getEntity')->willReturn($entity);
    $items->method('__get')->with('value')->willReturn($email);
    return $items;
  }

  /**
   * Validates an account's e-mail; the violations added.
   */
  protected function validate(mixed $items, bool $writing = FALSE, bool $live_elsewhere = TRUE, string $original_email = 'old@example.com'): array {
    $original = $this->account(FALSE, $original_email);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadUnchanged')->with('7')->willReturn($original);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('user')->willReturn($storage);

    $sync = $this->createMock(ContactSync::class);
    $sync->method('isWriting')->willReturn($writing);
    $sync->method('emailLiveOnOtherContact')->willReturnCallback(static fn (string $email, int $uid): bool => $live_elsewhere && $email === 'new@example.com' && $uid === 7);

    $violations = [];
    $context = $this->createMock(ExecutionContextInterface::class);
    $context->method('addViolation')->willReturnCallback(static function (string $message, array $parameters) use (&$violations): void {
      $violations[] = [$message, $parameters];
    });
    $validator = new AccountEmailConstraintValidator($entity_type_manager, $sync);
    $validator->initialize($context);
    $validator->validate($items, new AccountEmailConstraint(message: 'Taken: %email'));
    return $violations;
  }

  /**
   * A new e-mail another contact holds live is refused.
   */
  public function testRefused(): void {
    $this->assertSame([['Taken: %email', ['%email' => 'new@example.com']]], $this->validate($this->items($this->account(FALSE), ' new@example.com ')));
  }

  /**
   * What is not checked, or passes.
   */
  #[DataProvider('passProvider')]
  public function testPasses(string $case): void {
    $violations = match ($case) {
      'not a field' => $this->validate('new@example.com'),
      'not an account' => $this->validate($this->items($this->createMock(ContentEntityInterface::class), 'new@example.com')),
      'a new account' => $this->validate($this->items($this->account(TRUE), 'new@example.com')),
      'no e-mail' => $this->validate($this->items($this->account(FALSE), ' ')),
      'the sync writing' => $this->validate($this->items($this->account(FALSE), 'new@example.com'), TRUE),
      'the e-mail unchanged, letter case aside' => $this->validate($this->items($this->account(FALSE), 'New@Example.com'), FALSE, TRUE, 'new@example.com'),
      'held live by no other contact' => $this->validate($this->items($this->account(FALSE), 'new@example.com'), FALSE, FALSE),
    };
    $this->assertSame([], $violations);
  }

  public static function passProvider(): array {
    $cases = ['not a field', 'not an account', 'a new account', 'no e-mail', 'the sync writing', 'the e-mail unchanged, letter case aside', 'held live by no other contact'];
    return array_combine($cases, array_map(static fn (string $case): array => [$case], $cases));
  }

}
