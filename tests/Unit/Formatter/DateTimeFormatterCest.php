<?php

declare(strict_types=1);

namespace Tests\Unit\Formatter;

use App\Formatter\DateTimeFormatter;
use Tests\Support\UnitTester;

final class DateTimeFormatterCest
{
  public function formatsDatesInTheInterfaceLanguage(UnitTester $I): void
  {
    $date = new \DateTimeImmutable('2026-12-11 14:32:09', new \DateTimeZone('UTC'));
    $formatted = [];
    foreach (['fr', 'en', 'es', 'pt'] as $locale) {
      $formatted[$locale] = DateTimeFormatter::format($date, $locale);
      // Day, year and minutes, never the seconds.
      $I->assertStringContainsString('11', $formatted[$locale]);
      $I->assertStringContainsString('2026', $formatted[$locale]);
      $I->assertStringContainsString('32', $formatted[$locale]);
      $I->assertStringNotContainsString(':09', $formatted[$locale]);
    }
    $I->assertStringContainsString('déc', $formatted['fr']);
    $I->assertStringContainsString('14:32', $formatted['fr']);
    $I->assertStringContainsString('Dec', $formatted['en']);
    $I->assertStringContainsString('2:32', $formatted['en']);
    $I->assertStringContainsString('dic', $formatted['es']);
    $I->assertStringContainsString('dez', $formatted['pt']);
    $I->assertCount(4, array_unique($formatted));
  }

  public function followsThePhpDefaultLocale(UnitTester $I): void
  {
    $previous = \Locale::getDefault();
    try {
      \Locale::setDefault('en');
      $I->assertStringContainsString('Dec', DateTimeFormatter::format(new \DateTimeImmutable('2026-12-11 14:32')));
    } finally {
      \Locale::setDefault($previous);
    }
  }
}
