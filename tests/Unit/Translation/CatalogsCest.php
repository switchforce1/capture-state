<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use App\Translation\Locales;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\UnitTester;

final class CatalogsCest
{
  public function everyLanguageHasTheSameValidMessages(UnitTester $I): void
  {
    $reference = $this->messages(Locales::DEFAULT);
    $I->assertNotEmpty($reference);
    foreach (Locales::codes() as $locale) {
      $messages = $this->messages($locale);
      $I->assertSame([], array_keys(array_diff_key($reference, $messages)), "Keys missing in $locale");
      $I->assertSame([], array_keys(array_diff_key($messages, $reference)), "Unknown keys in $locale");
      foreach ($messages as $key => $message) {
        $I->assertNotNull(\MessageFormatter::create($locale, $message), "Invalid ICU message $locale:$key");
      }
    }
  }

  public function everyKeyBelongsToOneGroup(UnitTester $I): void
  {
    foreach (Locales::codes() as $locale) {
      $shared = array_intersect_key($this->messages($locale, 'technical'), $this->messages($locale, 'functional'));
      $I->assertSame([], array_keys($shared), "Keys in both groups for $locale");
    }
  }

  /** @return array<string, string> the technical and functional messages of a language, or of one group */
  private function messages(string $locale, ?string $group = null): array
  {
    if ($group === null) {
      return $this->messages($locale, 'technical') + $this->messages($locale, 'functional');
    }

    $flat = [];
    $walk = static function (array $data, string $prefix) use (&$walk, &$flat): void {
      foreach ($data as $key => $value) {
        if (is_array($value)) {
          $walk($value, $prefix.$key.'.');
        } else {
          $flat[$prefix.$key] = (string) $value;
        }
      }
    };
    $walk(Yaml::parseFile(dirname(__DIR__, 3)."/translations/$group/messages+intl-icu.$locale.yaml"), '');

    return $flat;
  }
}
