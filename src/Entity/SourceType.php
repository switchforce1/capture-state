<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Content types a source can return. The code (the enum value) is stored in
 * source.type_code; the label is what the interface displays.
 */
enum SourceType: string
{
  case JSON_URL = 'JSON_URL';
  case HTML_URL = 'HTML_URL';
  case XML_URL = 'XML_URL';

  public function label(): string
  {
    return match ($this) {
      self::JSON_URL => 'JSON',
      self::HTML_URL => 'HTML',
      self::XML_URL => 'XML',
    };
  }

  /** Accept header sent when the source does not define one. */
  public function acceptHeader(): string
  {
    return match ($this) {
      self::JSON_URL => 'application/json',
      self::HTML_URL => 'text/html, application/xhtml+xml;q=0.9',
      self::XML_URL => 'application/xml, text/xml;q=0.9',
    };
  }

  /**
   * @return array<string, string> labels indexed by code
   */
  public static function labels(): array
  {
    $labels = [];
    foreach (self::cases() as $type) {
      $labels[$type->value] = $type->label();
    }

    return $labels;
  }

  /**
   * @return array<string, string> codes indexed by label, for choice fields
   */
  public static function choices(): array
  {
    return array_flip(self::labels());
  }
}
