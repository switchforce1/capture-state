<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\ComparisonBuilder;
use App\Builder\SnapshotBuilder;
use App\Builder\SnapshotDeduplicator;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceType;
use App\Factory\SnapshotFactory;
use App\Repository\SnapshotRepository;
use Codeception\Stub;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

final class SnapshotDeduplicatorCest
{
  public function hashesTheTypeAndTheExactResponse(UnitTester $I): void
  {
    // Version20261228100000 computes the same in SQL.
    $I->assertSame(hash('sha256', "JSON_URL\n{\"a\":1}"), SnapshotDeduplicator::hash(SourceType::JSON_URL, '{"a":1}'));
    $I->assertNotSame(SnapshotDeduplicator::hash(SourceType::JSON_URL, '<a/>'), SnapshotDeduplicator::hash(SourceType::XML_URL, '<a/>'));
  }

  public function sharesTheContentOfAnIdenticalPreviousCapture(UnitTester $I): void
  {
    $source = $this->source();
    $first = $this->capture($source, '{"items":[1,2]}', 200, ['content-type' => ['application/json'], 'date' => ['Mon']]);
    // The date changes at each response: it is not compared, so the response is unchanged.
    $second = $this->deduplicator($first)->deduplicate($this->capture($source, '{"items":[1,2]}', 200, ['content-type' => ['application/json'], 'date' => ['Tue']]));

    $I->assertTrue($second->isUnchanged());
    $I->assertSame($first, $second->getPayloadSnapshot());
    $I->assertSame('{"items":[1,2]}', $second->getRawData());
    $I->assertSame(['items' => [1, 2]], $second->getData());
    $I->assertSame($first->getContentHash(), $second->getContentHash());

    // A third identical capture points to the one holding the content, never to a capture that shares it.
    $third = $this->deduplicator($second)->deduplicate($this->capture($source, '{"items":[1,2]}', 200, ['content-type' => ['application/json']]));
    $I->assertSame($first, $third->getPayloadSnapshot());
  }

  public function sharesTheContentButReportsAChangedResponse(UnitTester $I): void
  {
    $source = $this->source();
    $first = $this->capture($source, '{"error":"busy"}', 503, []);
    $second = $this->deduplicator($first)->deduplicate($this->capture($source, '{"error":"busy"}', 500, []));

    $I->assertFalse($second->isUnchanged());
    $I->assertSame($first, $second->getPayloadSnapshot());
  }

  public function keepsItsOwnContentWhenItDiffers(UnitTester $I): void
  {
    $source = $this->source();
    $first = $this->capture($source, '{"items":[1,2]}', 200, []);

    $second = $this->deduplicator($first)->deduplicate($this->capture($source, '{"items":[1,2,3]}', 200, []));
    $I->assertFalse($second->isUnchanged());
    $I->assertNull($second->getPayloadSnapshot());
    $I->assertSame('{"items":[1,2,3]}', $second->getRawData());

    // Same bytes, but parsed differently once (an older version of the normalizer): nothing shared.
    $older = $this->capture($source, '{"items":[1,2]}', 200, [])->setData(null);
    $third = $this->deduplicator($older)->deduplicate($this->capture($source, '{"items":[1,2]}', 200, []));
    $I->assertNull($third->getPayloadSnapshot());
    $I->assertFalse($third->isUnchanged());
  }

  public function firstCaptureOnlyGetsItsHash(UnitTester $I): void
  {
    $snapshot = $this->deduplicator(null)->deduplicate($this->capture($this->source(), 'ok', 200, []));

    $I->assertSame(SnapshotDeduplicator::hash(SourceType::JSON_URL, 'ok'), $snapshot->getContentHash());
    $I->assertNull($snapshot->getPayloadSnapshot());
    // Nothing to compare it with.
    $I->assertNull($snapshot->isUnchanged());
  }

  public function snapshotBuilderDeduplicatesWhatItCaptures(UnitTester $I): void
  {
    $source = $this->source();
    $previous = $this->capture($source, '{"ok":true}', 200, []);
    $builder = new SnapshotBuilder(
      new MockHttpClient(new MockResponse('{"ok":true}')),
      new SnapshotFactory(),
      null,
      null,
      $this->deduplicator($previous),
    );

    $snapshot = $builder->buildSnapshot($source);

    $I->assertTrue($snapshot->isUnchanged());
    $I->assertSame($previous, $snapshot->getPayloadSnapshot());
    $I->assertSame(['ok' => true], $snapshot->getData());
  }

  public function comparesIdenticalCapturesWithoutLookingForDifferences(UnitTester $I): void
  {
    $source = $this->source();
    $first = $this->capture($source, '{"a":1}', 200, []);
    // The same hash on another content: only the shortcut can find no difference.
    $second = $this->capture($source, '{"a":2}', 200, [])->setContentHash($first->getContentHash());
    $comparison = (new Comparison())->setSource($source)->setSnapshot1($first)->setSnapshot2($second);

    (new ComparisonBuilder())->refreshComparisonData($comparison);
    $I->assertSame('[]', $comparison->getMainData());
    $I->assertSame('[]', $comparison->getRevertData());

    // Another status: the comparison looks at the responses again.
    $second->setStatusCode(500);
    (new ComparisonBuilder())->refreshComparisonData($comparison);
    $I->assertStringContainsString('500', $comparison->getMainData());
  }

  private function source(): Source
  {
    $source = (new Source())->setLabel('Orders')->setUrl('https://api.example.test/orders');
    (new \ReflectionProperty(Source::class, 'id'))->setValue($source, 7);

    return $source;
  }

  /**
   * @param array<string, list<string>> $headers
   */
  private function capture(Source $source, string $raw, int $status, array $headers): Snapshot
  {
    return (new Snapshot())->setSource($source)->setRawData($raw)
      ->setData(json_decode($raw, true))
      ->setStatusCode($status)->setResponseHeaders($headers)
      ->setContentHash(SnapshotDeduplicator::hash($source->getType(), $raw));
  }

  private function deduplicator(?Snapshot $previous): SnapshotDeduplicator
  {
    return new SnapshotDeduplicator(Stub::make(SnapshotRepository::class, ['findLatestOf' => $previous]));
  }
}
