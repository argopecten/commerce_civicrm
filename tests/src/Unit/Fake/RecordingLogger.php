<?php

namespace Drupal\Tests\commerce_civicrm\Unit\Fake;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A logger channel that keeps what is logged, its placeholders filled in.
 */
final class RecordingLogger extends AbstractLogger implements LoggerChannelInterface {

  /**
   * The messages logged: [level, message].
   */
  public array $records = [];

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    $replacements = [];
    foreach ($context as $key => $value) {
      if (is_string($key) && (is_scalar($value) || $value instanceof \Stringable || $value === NULL)) {
        $replacements[$key] = (string) $value;
      }
    }
    $this->records[] = [$level, strtr((string) $message, $replacements)];
  }

  /**
   * The messages logged at one level, in order.
   */
  public function messages(string $level): array {
    return array_values(array_map(static fn (array $record): string => $record[1], array_filter($this->records, static fn (array $record): bool => $record[0] === $level)));
  }

  /**
   * {@inheritdoc}
   */
  public function setRequestStack(?RequestStack $requestStack = NULL) {}

  /**
   * {@inheritdoc}
   */
  public function setCurrentUser(?AccountInterface $current_user = NULL) {}

  /**
   * {@inheritdoc}
   */
  public function setLoggers(array $loggers) {}

  /**
   * {@inheritdoc}
   */
  public function addLogger(LoggerInterface $logger, $priority = 0) {}

}
