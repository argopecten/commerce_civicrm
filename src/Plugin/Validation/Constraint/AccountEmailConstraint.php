<?php

namespace Drupal\commerce_civicrm\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Refuses a WS user account's new e-mail another CiviCRM contact holds live.
 *
 * Added to the user entity's mail field by
 * commerce_civicrm_entity_base_field_info_alter(). A new account is not
 * checked; records under an archive location type do not count.
 */
#[Constraint(
  id: 'CommerceCivicrmAccountEmail',
  label: new TranslatableMarkup('E-mail held by another CiviCRM contact', [], ['context' => 'Validation'])
)]
class AccountEmailConstraint extends SymfonyConstraint {

  /**
   * Violation message.
   *
   * @var string
   */
  public $message = 'The e-mail address %email belongs to another customer in our records. Please contact customer support to change your e-mail address.';

  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    ?string $message = NULL,
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
    $this->message = $message ?? $this->message;
  }

}
