<?php

declare(strict_types=1);

namespace Tests\Unit\Formatter;

use App\Entity\SourceType;
use App\Formatter\SourceContentNormalizer;
use App\Formatter\UnreadableContentException;
use Tests\Support\UnitTester;

final class SourceContentNormalizerCest
{
  public function typesHaveUppercaseCodesAndLabels(UnitTester $I): void
  {
    $I->assertSame(['JSON_URL' => 'JSON', 'HTML_URL' => 'HTML', 'XML_URL' => 'XML', 'WEB_PAGE' => 'Web'], SourceType::labels());
    // The label of a web page is a word: its choice label is translated.
    $I->assertSame(['JSON' => 'JSON_URL', 'HTML' => 'HTML_URL', 'XML' => 'XML_URL', 'source_type.web_page' => 'WEB_PAGE'], SourceType::choices());
    foreach (SourceType::cases() as $type) {
      $I->assertSame(strtoupper($type->value), $type->value);
    }
  }

  public function convertsXmlToKeyedTree(UnitTester $I): void
  {
    $xml = '<?xml version="1.0"?><catalog><item id="1">Carnet <!-- note --><price>12</price></item><item id="2"/></catalog>';

    $I->assertSame([
      'catalog' => [
        'item[1]' => ['@id' => '1', 'price[1]' => ['#text' => '12'], '#text' => 'Carnet'],
        'item[2]' => ['@id' => '2'],
      ],
    ], (new SourceContentNormalizer())->toData(SourceType::XML_URL, $xml));
  }

  public function convertsHtmlToKeyedTree(UnitTester $I): void
  {
    $data = (new SourceContentNormalizer())->toData(
      SourceType::HTML_URL,
      '<!doctype html><title>Accueil</title><DIV class="card">Bonjour <b>vous</b>   !</div>',
    );

    $I->assertSame(['#text' => 'Accueil'], $data['html']['head[1]']['title[1]']);
    $I->assertSame(
      ['@class' => 'card', 'b[1]' => ['#text' => 'vous'], '#text' => 'Bonjour !'],
      $data['html']['body[1]']['div[1]'],
    );
  }

  public function ignoresExternalXmlEntities(UnitTester $I): void
  {
    $xml = '<!DOCTYPE a [<!ENTITY secret SYSTEM "file:///etc/passwd">]><a>&secret;</a>';

    $I->assertSame(['a' => []], (new SourceContentNormalizer())->toData(SourceType::XML_URL, $xml));
  }

  public function rejectsUnreadableContent(UnitTester $I): void
  {
    $normalizer = new SourceContentNormalizer();

    $I->assertNull($normalizer->toData(SourceType::XML_URL, '<a><b></a>'));
    $I->assertNull($normalizer->toData(SourceType::JSON_URL, '<a/>'));
    $I->expectThrowable(UnreadableContentException::class, fn () => $normalizer->normalize(SourceType::XML_URL, 'not xml'));
    $I->expectThrowable(\JsonException::class, fn () => $normalizer->normalize(SourceType::JSON_URL, '{invalid'));
  }
}
