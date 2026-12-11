<?php

declare(strict_types=1);

namespace App\Formatter;

use App\Entity\SourceType;

/**
 * Turns a raw response into the structure used by comparisons.
 *
 * JSON is decoded as is. XML and HTML become a tree of objects where:
 * - "name[n]" is the n-th child element with that name (1-based, so a path
 *   stays stable when a sibling of another name is added),
 * - "@name" is an attribute,
 * - "#text" is the element's own text, whitespace collapsed.
 * Comments and whitespace-only text are ignored.
 */
final class SourceContentNormalizer
{
  /**
   * Structure compared by ComparisonBuilder: objects for JSON objects and elements.
   *
   * @throws UnreadableContentException
   */
  public function normalize(SourceType $type, string $raw): mixed
  {
    if ($type === SourceType::JSON_URL) {
      try {
        return json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
      } catch (\JsonException $exception) {
        throw new UnreadableContentException('Invalid capture JSON.', 0, $exception);
      }
    }

    $document = $this->parse($type, $raw);
    $root = $document->documentElement;
    if ($root === null) {
      throw new UnreadableContentException(sprintf('The %s capture has no root element.', $type->label()));
    }

    return (object) [$this->name($root) => $this->element($root)];
  }

  /**
   * Value stored in Snapshot::$data, or null when the content cannot be read.
   *
   * @return array<mixed>|null
   */
  public function toData(SourceType $type, string $raw): ?array
  {
    if ($type === SourceType::JSON_URL) {
      $data = json_decode($raw, true);

      return is_array($data) ? $data : null;
    }

    try {
      return json_decode(
        json_encode($this->normalize($type, $raw), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        true,
        512,
        JSON_THROW_ON_ERROR,
      );
    } catch (\JsonException) {
      return null;
    }
  }

  private function parse(SourceType $type, string $raw): \Dom\Document
  {
    try {
      return $type === SourceType::XML_URL
        // External entities are not loaded and the network is never used.
        ? \Dom\XMLDocument::createFromString($raw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
        : \Dom\HTMLDocument::createFromString($raw, LIBXML_NOERROR);
    } catch (\Exception|\ValueError $exception) {
      throw new UnreadableContentException(sprintf('Invalid capture %s.', $type->label()), 0, $exception);
    }
  }

  private function element(\Dom\Element $element): \stdClass
  {
    $node = new \stdClass();
    foreach ($element->attributes as $attribute) {
      $node->{'@'.$attribute->name} = $attribute->value;
    }

    $positions = [];
    $text = [];
    foreach ($element->childNodes as $child) {
      if ($child instanceof \Dom\Element) {
        $name = $this->name($child);
        $positions[$name] = ($positions[$name] ?? 0) + 1;
        $node->{sprintf('%s[%d]', $name, $positions[$name])} = $this->element($child);
      } elseif ($child instanceof \Dom\Text) {
        $value = trim((string) preg_replace('/\s+/u', ' ', $child->textContent));
        if ($value !== '') {
          $text[] = $value;
        }
      }
    }
    if ($text !== []) {
      $node->{'#text'} = implode(' ', $text);
    }

    return $node;
  }

  private function name(\Dom\Element $element): string
  {
    return $element->prefix === null ? $element->localName : $element->prefix.':'.$element->localName;
  }
}
