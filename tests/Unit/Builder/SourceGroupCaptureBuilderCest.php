<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\SnapshotBuilder;
use App\Builder\SourceGroupCaptureBuilder;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupSnapshot;
use App\Factory\SnapshotFactory;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\Support\UnitTester;

final class SourceGroupCaptureBuilderCest
{
  public function capturesEverySourceAndSkipsTheFailingOnes(UnitTester $I): void
  {
    $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => match (true) {
      str_contains($url, 'down') => new MockResponse('', ['error' => 'Connection refused']),
      str_contains($url, 'broken') => new MockResponse('unavailable', ['http_code' => 503]),
      default => new MockResponse('{"ok":true}'),
    });
    $group = new SourceGroup();
    $sources = ['up' => 'https://example.test/up', 'down' => 'https://example.test/down', 'broken' => 'https://example.test/broken', 'invalid' => 'not a url'];
    foreach ($sources as $label => $url) {
      $group->addSource(new Source()->setLabel($label)->setUrl($url));
    }
    $groupSnapshot = new SourceGroupSnapshot()->setSourceGroup($group);

    $builder = new SourceGroupCaptureBuilder(new SnapshotBuilder($client, new SnapshotFactory()), $this->keyTranslator());
    ['snapshots' => $snapshots, 'errors' => $errors] = $builder->capture($groupSnapshot);

    $I->assertCount(2, $snapshots);
    $I->assertSame('up', $snapshots[0]->getSource()->getLabel());
    $I->assertSame(['ok' => true], $snapshots[0]->getData());
    $I->assertSame(200, $snapshots[0]->getStatusCode());
    $I->assertSame($groupSnapshot, $snapshots[0]->getSourceGroupSnapshot());
    // An error status is an answer: it is captured, to be compared.
    $I->assertSame('broken', $snapshots[1]->getSource()->getLabel());
    $I->assertSame(503, $snapshots[1]->getStatusCode());
    $I->assertCount(2, $groupSnapshot->getSnapshots());
    $I->assertSame(['error.fetch_failed', 'error.invalid_url'], $errors);
  }

  /** Returns the translation key, to check which error each source raised. */
  private function keyTranslator(): TranslatorInterface
  {
    return new class implements TranslatorInterface {
      public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
      {
        return $id;
      }

      public function getLocale(): string
      {
        return 'fr';
      }
    };
  }
}
