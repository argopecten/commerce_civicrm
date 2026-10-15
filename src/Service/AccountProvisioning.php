<?php

namespace Drupal\commerce_civicrm\Service;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;

/**
 * WS user accounts for the people CiviCRM knows by e-mail.
 *
 * A person whose e-mail no WS user account has, but CiviCRM holds as a live
 * record on a contact without one, gets a WS user account at the first login
 * or password-reset attempt; ContactSync::linkAccount() links it to the
 * contact when it is saved. What counts as a live record is
 * ContactSync::emailHolders()'s: any location type but Delivery and the
 * archive types, on an Individual that is not trashed.
 */
class AccountProvisioning {

  /**
   * CiviCRM holds the e-mail live on a contact without a WS user account.
   */
  const KNOWN_CONTACT = 'contact';

  /**
   * CiviCRM holds the e-mail live only on contacts with a WS user account.
   */
  const KNOWN_ACCOUNT = 'account';

  /**
   * The user data name keeping where a created account's person goes on to.
   */
  const RETURN_KEY = 'return';

  /**
   * The logger service.
   */
  protected LoggerChannelInterface $logger;

  /**
   * Constructs an AccountProvisioning object.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ContactSync $contactSync,
    protected readonly PasswordGeneratorInterface $passwordGenerator,
    protected readonly UserDataInterface $userData,
    protected readonly LanguageManagerInterface $languageManager,
    LoggerChannelFactoryInterface $logger_factory,
  ) {
    $this->logger = $logger_factory->get('commerce_civicrm');
  }

  /**
   * Whether a WS user account has this name or e-mail.
   *
   * @param string $identifier
   *   The name or e-mail.
   * @param bool $mail_only
   *   Whether to look at the account e-mails only.
   */
  public function accountExists(string $identifier, bool $mail_only = FALSE): bool {
    $identifier = trim($identifier);
    if ($identifier === '') {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('user');
    foreach ($mail_only ? ['mail'] : ['mail', 'name'] as $field) {
      $count = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition($field, $identifier)
        ->count()
        ->execute();
      if ($count) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * What CiviCRM knows of an e-mail.
   *
   * @return string
   *   KNOWN_CONTACT, KNOWN_ACCOUNT, or '' when CiviCRM holds it as no live
   *   record.
   */
  public function crmKnows(string $email): string {
    $holders = $this->contactSync->knownEmailHolders($email);
    if ($holders['live']) {
      return self::KNOWN_CONTACT;
    }
    return $holders['live_with_account'] ? self::KNOWN_ACCOUNT : '';
  }

  /**
   * Creates the WS user account of a person CiviCRM knows by e-mail.
   *
   * Saving it runs ContactSync::linkAccount(), which links it to the contact.
   *
   * @param string $email
   *   The e-mail.
   * @param string|null $return
   *   The local path the person goes on to after setting the password through
   *   the one-time login link; NULL to stay on the WS user account page.
   *
   * @return \Drupal\user\UserInterface|null
   *   The account; NULL when it could not be saved.
   */
  public function createAccount(string $email, ?string $return = NULL): ?UserInterface {
    $email = trim($email);
    $langcode = $this->languageManager->getCurrentLanguage()->getId();
    try {
      /** @var \Drupal\user\UserInterface $account */
      $account = $this->entityTypeManager->getStorage('user')->create([
        'mail' => $email,
        'init' => $email,
        'name' => $this->uniqueName($email),
        'pass' => $this->passwordGenerator->generate(32),
        'status' => 1,
        'langcode' => $langcode,
        'preferred_langcode' => $langcode,
      ]);
      $account->save();
    }
    catch (\Exception $e) {
      $this->logger->error('Creating the WS user account of @email failed: @error', [
        '@email' => $email,
        '@error' => $e->getMessage(),
      ]);
      return NULL;
    }
    $return = self::localPath($return);
    if ($return !== NULL) {
      $this->userData->set('commerce_civicrm', (int) $account->id(), self::RETURN_KEY, $return);
    }
    return $account;
  }

  /**
   * Where a created account's person goes on to, handed out once.
   *
   * @return string|null
   *   The local path; NULL when there is none.
   */
  public function takeReturn(UserInterface $account): ?string {
    $uid = (int) $account->id();
    $return = $this->userData->get('commerce_civicrm', $uid, self::RETURN_KEY);
    if ($return === NULL) {
      return NULL;
    }
    $this->userData->delete('commerce_civicrm', $uid, self::RETURN_KEY);
    return self::localPath(is_string($return) ? $return : NULL);
  }

  /**
   * A WS username made from an e-mail.
   *
   * The local part, in the characters Drupal's username rule always allows
   * but "@", which the WS keeps out of usernames; 50 characters at most, so a
   * suffix keeping it unique stays within Drupal's 60.
   */
  public static function nameFromEmail(string $email): string {
    $email = trim($email);
    $local = strstr($email, '@', TRUE);
    $name = preg_replace("/[^A-Za-z0-9._'+-]+/", '', $local === FALSE ? $email : $local) ?? '';
    $name = substr($name, 0, 50);
    return $name !== '' ? $name : 'customer';
  }

  /**
   * A local path, or NULL for anything that is not one.
   */
  public static function localPath(?string $path): ?string {
    if ($path === NULL || !str_starts_with($path, '/') || str_starts_with($path, '//') || UrlHelper::isExternal($path)) {
      return NULL;
    }
    return $path;
  }

  /**
   * A WS username made from an e-mail that no WS user account has yet.
   */
  protected function uniqueName(string $email): string {
    $base = self::nameFromEmail($email);
    $storage = $this->entityTypeManager->getStorage('user');
    $name = $base;
    for ($suffix = 2; $storage->getQuery()->accessCheck(FALSE)->condition('name', $name)->count()->execute(); $suffix++) {
      $name = $base . '_' . $suffix;
    }
    return $name;
  }

}
