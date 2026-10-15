<?php

namespace Drupal\commerce_civicrm\Util;

/**
 * Splits a monetary total proportionally across weighted parts.
 *
 * Used to distribute a paid amount over bundle components (or to scale
 * directive amounts to a renewal charge) so the parts sum exactly to the
 * total: every part but the last is rounded to whole units (forints) by
 * default, the last takes the remainder.
 */
final class AmountSplitter {

  /**
   * Splits a total proportionally to the given weights.
   *
   * @param string $total
   *   The total amount as a decimal string.
   * @param string[] $weights
   *   Positive weights (e.g. component standalone prices) as decimal strings.
   * @param int $scale
   *   Number of decimal places the parts are rounded to (0: whole units).
   *
   * @return string[]
   *   Amounts (decimal strings, same keys as $weights) summing to $total,
   *   written with the total's decimal places (at least $scale).
   */
  public static function splitProportionally(string $total, array $weights, int $scale = 0): array {
    if ($weights === []) {
      return [];
    }

    // The last part takes the exact remainder, so the output keeps the
    // total's decimal places: any fraction of the total lands there.
    $point = strpos($total, '.');
    $precision = max($scale, $point === FALSE ? 0 : strlen($total) - $point - 1);

    $weight_sum = '0';
    foreach ($weights as $weight) {
      $weight_sum = bcadd($weight_sum, $weight, 6);
    }

    $keys = array_keys($weights);
    $last = count($keys) - 1;
    $amounts = [];
    $allocated = '0';

    foreach ($keys as $i => $key) {
      if ($i === $last) {
        $amounts[$key] = bcsub($total, $allocated, $precision);
        continue;
      }
      // Degenerate case (all weights zero): split evenly.
      $exact = bccomp($weight_sum, '0', 6) === 0
        ? bcdiv($total, (string) count($keys), 6)
        : bcdiv(bcmul($total, $weights[$key], 6), $weight_sum, 6);
      $share = self::round($exact, $scale);
      $amounts[$key] = bcadd($share, '0', $precision);
      $allocated = bcadd($allocated, $share, $precision);
    }

    return $amounts;
  }

  /**
   * Rounds a decimal string half away from zero to the given scale.
   */
  private static function round(string $amount, int $scale): string {
    $half = bcdiv('5', bcpow('10', (string) ($scale + 1)), $scale + 1);
    return bccomp($amount, '0', 6) < 0
      ? bcsub($amount, $half, $scale)
      : bcadd($amount, $half, $scale);
  }

}
