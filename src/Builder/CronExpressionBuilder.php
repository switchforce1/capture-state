<?php

declare(strict_types=1);

namespace App\Builder;

use Cron\CronExpression;

/**
 * Converts between the frequencies offered in the schedule form and cron
 * expressions, and computes the dates an expression gives.
 *
 * @phpstan-type Frequency array{mode: string, minute?: int|string|null, time?: string|null, weekday?: int|string|null, monthDay?: int|string|null, expression?: string|null}
 */
final class CronExpressionBuilder
{
  public const QUARTER_HOUR = 'quarter_hour';
  public const HALF_HOUR = 'half_hour';
  public const HOURLY = 'hourly';
  public const DAILY = 'daily';
  public const WEEKDAYS = 'weekdays';
  public const WEEKLY = 'weekly';
  public const MONTHLY = 'monthly';
  public const CUSTOM = 'custom';

  public const MODES = [
    self::QUARTER_HOUR, self::HALF_HOUR, self::HOURLY, self::DAILY,
    self::WEEKDAYS, self::WEEKLY, self::MONTHLY, self::CUSTOM,
  ];

  /** @param Frequency $frequency */
  public static function build(array $frequency): string
  {
    $minuteOfHour = (int) ($frequency['minute'] ?? 0);
    $time = preg_match('/^(\d{1,2}):(\d{2})/', (string) ($frequency['time'] ?? ''), $matches) === 1
      ? ((int) $matches[2]).' '.((int) $matches[1])
      : null;
    $weekday = (string) ($frequency['weekday'] ?? '1');
    $monthDay = (string) ($frequency['monthDay'] ?? '1');

    // Without a time, the empty expression is reported as a missing value.
    return match ($frequency['mode']) {
      self::QUARTER_HOUR => '*/15 * * * *',
      self::HALF_HOUR => '*/30 * * * *',
      self::HOURLY => "$minuteOfHour * * * *",
      self::DAILY => $time === null ? '' : "$time * * *",
      self::WEEKDAYS => $time === null ? '' : "$time * * 1-5",
      self::WEEKLY => $time === null ? '' : "$time * * $weekday",
      self::MONTHLY => $time === null ? '' : "$time $monthDay * *",
      default => trim((string) ($frequency['expression'] ?? '')),
    };
  }

  /**
   * The form values of an expression; "custom" when no frequency matches it.
   *
   * @return Frequency
   */
  public static function parse(string $expression): array
  {
    $values = ['mode' => self::CUSTOM, 'minute' => 0, 'time' => '08:00', 'weekday' => 1, 'monthDay' => '1', 'expression' => $expression];
    if (!CronExpression::isValidExpression($expression)) {
      return $values;
    }

    // Resolves the @hourly, @daily... shortcuts.
    $parts = new CronExpression($expression)->getParts();
    [$minute, $hour, $monthDay, $month, $weekday] = $parts;
    if ($month !== '*') {
      return $values;
    }
    if ($hour === '*' && $monthDay === '*' && $weekday === '*') {
      return match (true) {
        $minute === '*/15' => ['mode' => self::QUARTER_HOUR] + $values,
        $minute === '*/30' => ['mode' => self::HALF_HOUR] + $values,
        ctype_digit($minute) => ['mode' => self::HOURLY, 'minute' => (int) $minute] + $values,
        default => $values,
      };
    }
    if (!ctype_digit($minute) || !ctype_digit($hour)) {
      return $values;
    }

    $values = ['time' => sprintf('%02d:%02d', $hour, $minute)] + $values;

    return match (true) {
      $monthDay === '*' && $weekday === '*' => ['mode' => self::DAILY] + $values,
      $monthDay === '*' && $weekday === '1-5' => ['mode' => self::WEEKDAYS] + $values,
      $monthDay === '*' && ctype_digit($weekday) => ['mode' => self::WEEKLY, 'weekday' => (int) $weekday % 7] + $values,
      $weekday === '*' && ($monthDay === 'L' || (ctype_digit($monthDay) && (int) $monthDay <= 28)) => ['mode' => self::MONTHLY, 'monthDay' => (string) $monthDay] + $values,
      default => $values,
    };
  }

  /** Whether the expression is well formed and gives at least one date (unlike "0 0 31 2 *"). */
  public static function isUsable(string $expression): bool
  {
    if (!CronExpression::isValidExpression($expression)) {
      return false;
    }
    try {
      new CronExpression($expression)->getNextRunDate();

      return true;
    } catch (\RuntimeException) {
      return false;
    }
  }

  /**
   * @return list<\DateTimeImmutable> The next runs strictly after $now, in the given time zone.
   */
  public static function nextRuns(string $expression, \DateTimeZone $timezone, int $count = 1, \DateTimeImmutable $now = new \DateTimeImmutable()): array
  {
    $cron = new CronExpression($expression);
    $runs = [];
    $from = $now->setTimezone($timezone);
    while (count($runs) < $count) {
      $runs[] = $from = \DateTimeImmutable::createFromInterface($cron->getNextRunDate($from));
    }

    return $runs;
  }

  /**
   * Smallest gap, in seconds, between two runs of an active day, the passage
   * from one day to the next included. Stops at the first gap below $enough.
   */
  public static function shortestInterval(string $expression, int $enough = 0): int
  {
    [$minute, $hour] = new CronExpression($expression)->getParts();
    $cron = new CronExpression("$minute $hour * * *");
    $start = new \DateTimeImmutable('2026-01-05 00:00:00', new \DateTimeZone('UTC'));
    $previous = $cron->getNextRunDate($start, 0, true)->getTimestamp();
    $end = $previous + 86400;
    $shortest = 86400;
    while ($previous < $end && $shortest >= $enough) {
      $next = $cron->getNextRunDate('@'.$previous, 0, false, 'UTC')->getTimestamp();
      $shortest = min($shortest, $next - $previous);
      $previous = $next;
    }

    return $shortest;
  }
}
