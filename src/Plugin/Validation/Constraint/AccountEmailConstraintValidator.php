<?php

namespace Drupal\commerce_civicrm\Plugin\Validation\Constraint;

use Drupal\commerce_civicrm\Service\ContactSync;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the CommerceCivicrmAccountEmail constraint.
 *
 * An existing WS user account whose e-mail changes, letter case aside, to one
 * a live CiviCRM record of another contact holds is refused.
 */
class AccountEmailConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  /**
   * Constructs an AccountEmailConstraintValidator object.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ContactSync $contactSync,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('commerce_civicrm.contact_sync'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $items, Constraint $constraint): void {
    if (!$items instanceof FieldItemListInterface) {
      return;
    }
    $account = $items->getEntity();
    $email = trim((string) $items->value);
    if (!$account instanceof UserInterface || $account->isNew() || $email === '' || $this->contactSync->isWriting()) {
      return;
    }
    $original = $this->entityTypeManager->getStorage('user')->loadUnchanged($account->id());
    if ($original instanceof UserInterface && ContactSync::sameEmail($original->getEmail(), $email)) {
      return;
    }
    if ($this->contactSync->emailLiveOnOtherContact($email, (int) $account->id())) {
      $this->context->addViolation($constraint->message, ['%email' => $email]);
    }
  }

}
