<?php

declare(strict_types=1);

namespace App\Formatter;

use App\Builder\CronExpressionBuilder;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Describes a cron expression in the interface language: "Every day at 08:00". */
final class CronFormatter
{
  public function __construct(private readonly TranslatorInterface $translator)
  {
  }

  public function describe(string $expression): string
  {
    $frequency = CronExpressionBuilder::parse($expression);
    if ($frequency['mode'] === CronExpressionBuilder::CUSTOM) {
      return $expression;
    }

    return $this->translator->trans('schedule.describe.'.$frequency['mode'], [
      'minute' => sprintf('%02d', $frequency['minute']),
      'time' => $frequency['time'],
      'weekday' => $this->translator->trans('schedule.weekday.'.$frequency['weekday']),
      'day' => $frequency['monthDay'],
    ]);
  }
}
