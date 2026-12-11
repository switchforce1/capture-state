<?php

declare(strict_types=1);

namespace App\Translation;

/**
 * Interface languages. Keep in step with framework.enabled_locales in
 * config/packages/translation.yaml and the translations/technical and translations/functional catalogs.
 */
final class Locales
{
  public const string DEFAULT = 'fr';

  /** Native names, shown in the language switchers. */
  public const array NAMES = [
    'fr' => 'Français',
    'en' => 'English',
    'es' => 'Español',
    'pt' => 'Português',
  ];

  /** @return list<string> */
  public static function codes(): array
  {
    return array_keys(self::NAMES);
  }

  public static function isSupported(?string $locale): bool
  {
    return $locale !== null && isset(self::NAMES[$locale]);
  }
}
