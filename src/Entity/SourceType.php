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
  /** A page for people: captured like HTML, and the only type that can hold web journeys. */
  case WEB_PAGE = 'WEB_PAGE';

  public function label(): string
  {
    return match ($this) {
      self::JSON_URL => 'JSON',
      self::HTML_URL => 'HTML',
      self::XML_URL => 'XML',
      self::WEB_PAGE => 'Web',
    };
  }

  /** Label of the choice fields and badges: a translation key when the label is a word. */
  public function choiceLabel(): string
  {
    return $this === self::WEB_PAGE ? 'source_type.web_page' : $this->label();
  }

  /** Whether the content is an HTML document. */
  public function isHtml(): bool
  {
    return $this === self::HTML_URL || $this === self::WEB_PAGE;
  }

  /** Accept header sent when the source does not define one. */
  public function acceptHeader(): string
  {
    return match ($this) {
      self::JSON_URL => 'application/json',
      self::HTML_URL, self::WEB_PAGE => 'text/html, application/xhtml+xml;q=0.9',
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
    $choices = [];
    foreach (self::cases() as $type) {
      $choices[$type->choiceLabel()] = $type->value;
    }

    return $choices;
  }
}
