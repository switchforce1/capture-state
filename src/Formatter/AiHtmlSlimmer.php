<?php

declare(strict_types=1);

namespace App\Formatter;

/**
 * Lightens an HTML capture before it is sent to an AI: scripts, styles, links
 * to resources (style sheets, icons, preloads), templates, inline SVG drawings
 * and comments go, and runs of white space shrink to one. A page is often more code than content, and these parts
 * would take most of the size allowed per analysis. The visible text, the
 * structure and the attributes stay.
 */
final class AiHtmlSlimmer
{
  private const REMOVED = ['script', 'style', 'noscript', 'template', 'link'];
  /** White space is kept as written inside these elements. */
  private const PREFORMATTED = ['pre', 'textarea'];

  public function slim(string $html): string
  {
    $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    foreach (self::REMOVED as $name) {
      foreach ([...$document->getElementsByTagName($name)] as $element) {
        $element->remove();
      }
    }
    // An inline drawing keeps its element, attributes included, without its paths.
    foreach ([...$document->getElementsByTagName('svg')] as $svg) {
      $svg->replaceChildren();
    }
    $this->clean($document);

    return trim($document->saveHtml());
  }

  private function clean(\Dom\Node $node): void
  {
    foreach ([...$node->childNodes] as $child) {
      if ($child instanceof \Dom\Comment) {
        $child->remove();
      } elseif ($child instanceof \Dom\Text) {
        if (!$this->isPreformatted($child)) {
          $text = preg_replace('/\s+/u', ' ', $child->data) ?? $child->data;
          // Text made only of white space between two elements disappears.
          $text === ' ' ? $child->remove() : $child->data = $text;
        }
      } else {
        $this->clean($child);
      }
    }
  }

  private function isPreformatted(\Dom\Node $node): bool
  {
    for ($parent = $node->parentElement; $parent !== null; $parent = $parent->parentElement) {
      if (in_array(strtolower($parent->localName), self::PREFORMATTED, true)) {
        return true;
      }
    }

    return false;
  }
}
