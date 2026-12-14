<?php

namespace Tests\Unit\Api;

use App\Api\ApiNormalizer;
use App\Entity\Snapshot;
use App\Entity\Source;
use Tests\Support\UnitTester;

final class ApiNormalizerCest
{
  public function describesASourceWithoutItsSecrets(UnitTester $I): void
  {
    $source = (new Source())->setLabel('Orders')->setUrl('https://example.test/orders')
      ->setHeaders('{"Authorization": "Bearer secret-token", "Accept": "application/json"}')
      ->setCookies('session=secret-cookie')->setBody('{"password": "secret-body"}');
    $data = (new ApiNormalizer())->source($source);

    $I->assertSame(['Authorization', 'Accept'], $data['header_names']);
    $I->assertStringNotContainsString('secret', json_encode($data));
  }

  public function returnsTheContentInParts(UnitTester $I): void
  {
    $snapshot = (new Snapshot())->setSource((new Source())->setLabel('Page')->setUrl('https://example.test'))
      ->setRawData('Évolution du prix : 12 €')->setStatusCode(200)->setResponseHeaders([]);
    $normalizer = new ApiNormalizer();

    $I->assertArrayNotHasKey('content', $normalizer->capture($snapshot));
    $whole = $normalizer->capture($snapshot, true);
    $I->assertSame(['Évolution du prix : 12 €', 24, false], [$whole['content'], $whole['content_length'], $whole['content_truncated']]);
    // Characters, not bytes: a part never cuts a multibyte character.
    $part = $normalizer->capture($snapshot, true, 9, 1);
    $I->assertSame(['volution ', 1, true], [$part['content'], $part['content_offset'], $part['content_truncated']]);
    $end = $normalizer->capture($snapshot, true, 100, 23);
    $I->assertSame(['€', false], [$end['content'], $end['content_truncated']]);
    $I->assertSame('', $normalizer->capture($snapshot, true, 10, 500)['content']);
  }
}
