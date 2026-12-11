<?php

declare(strict_types=1);

namespace App\Formatter;

/**
 * Dates shown outside Twig (entity labels, generated texts), in the format of
 * the interface language: Symfony sets the PHP default locale to the request's.
 * Templates use |format_datetime('medium', 'short') for the same result.
 */
final class DateTimeFormatter
{
  public static function format(\DateTimeInterface $date, ?string $locale = null): string
  {
    $formatter = new \IntlDateFormatter(
      $locale ?? \Locale::getDefault(),
      \IntlDateFormatter::MEDIUM,
      \IntlDateFormatter::SHORT,
      $date->getTimezone(),
    );

    return (string) $formatter->format($date);
  }
}
