<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\CronExpressionBuilder;
use Tests\Support\UnitTester;

final class CronExpressionBuilderCest
{
  public function convertsFrequenciesBothWays(UnitTester $I): void
  {
    foreach ([
      '*/15 * * * *' => ['mode' => 'quarter_hour'],
      '*/30 * * * *' => ['mode' => 'half_hour'],
      '20 * * * *' => ['mode' => 'hourly', 'minute' => 20],
      '30 8 * * *' => ['mode' => 'daily', 'time' => '08:30'],
      '0 9 * * 1-5' => ['mode' => 'weekdays', 'time' => '09:00'],
      '0 8 * * 0' => ['mode' => 'weekly', 'time' => '08:00', 'weekday' => 0],
      '0 6 L * *' => ['mode' => 'monthly', 'time' => '06:00', 'monthDay' => 'L'],
      '0 8 1 1 *' => ['mode' => 'custom', 'expression' => '0 8 1 1 *'],
      '0 8-18 * * *' => ['mode' => 'custom', 'expression' => '0 8-18 * * *'],
    ] as $expression => $frequency) {
      $parsed = CronExpressionBuilder::parse($expression);
      $I->assertEquals($frequency, array_intersect_key($parsed, $frequency), $expression);
      $I->assertSame($expression, CronExpressionBuilder::build($parsed));
    }
    $I->assertSame('daily', CronExpressionBuilder::parse('@daily')['mode']);
    $I->assertSame('custom', CronExpressionBuilder::parse('not a cron')['mode']);
    $I->assertSame('', CronExpressionBuilder::build(['mode' => 'daily', 'time' => null]));
  }

  public function listsTheNextRunsInTheTimeZone(UnitTester $I): void
  {
    $runs = CronExpressionBuilder::nextRuns('0 8 * * 1-5', new \DateTimeZone('Europe/Paris'), 3, new \DateTimeImmutable('2026-12-10 12:00:00 UTC'));

    $I->assertSame(
      ['2026-12-11T08:00:00+01:00', '2026-12-14T08:00:00+01:00', '2026-12-15T08:00:00+01:00'],
      array_map(static fn (\DateTimeImmutable $run): string => $run->format(\DATE_ATOM), $runs),
    );
  }

  public function findsTheShortestIntervalOfTheWholeDay(UnitTester $I): void
  {
    $I->assertSame(120, CronExpressionBuilder::shortestInterval('0,10,20,30,40,50,52 * * * *'));
    $I->assertSame(900, CronExpressionBuilder::shortestInterval('*/15 * * * *'));
    $I->assertSame(86400, CronExpressionBuilder::shortestInterval('0 8 1 * *'));
  }
}
