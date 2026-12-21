<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\ComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceType;
use Tests\Support\UnitTester;

/**
 * Breaking changes of a comparison of JSON captures: fields removed and types
 * changed, apart from added fields, changed values and list items.
 */
final class BreakingChangesCest
{
  public function countsRemovedFieldsAndChangedTypes(UnitTester $I): void
  {
    $comparison = $this->compare(new Source(),
      ['id' => 1, 'name' => 'a', 'price' => 10, 'tags' => ['x'], 'owner' => ['id' => 3, 'email' => 'e'], 'items' => [['id' => 1], ['id' => 2]]],
      ['id' => '1', 'name' => 'b', 'price' => 10.5, 'tags' => 'x', 'owner' => ['id' => 3], 'items' => [['id' => 1]], 'added' => true],
    );

    // id: integer to string; tags: list to string; owner.email removed. Not: name (value),
    // price (still a number), the second item of items (data), added (compatible).
    $I->assertSame(3, $comparison->getBreakingChanges());
    $I->assertTrue($comparison->isBreaking());
  }

  public function additionsAreCompatible(UnitTester $I): void
  {
    $comparison = $this->compare(new Source(), ['id' => 1, 'meta' => new \stdClass()], ['id' => 2, 'meta' => ['page' => 1], 'extra' => null]);

    $I->assertSame(0, $comparison->getBreakingChanges());
    $I->assertFalse($comparison->isBreaking());
    $I->assertTrue($comparison->isChanged());
  }

  public function nullCountsAsATypeChangeButIgnoredPathsDoNot(UnitTester $I): void
  {
    $source = (new Source())->setComparisonRulesText('ignore meta');
    $comparison = $this->compare($source, ['email' => 'e', 'meta' => ['a' => 1]], ['email' => null, 'meta' => []], ['content-type' => ['application/json']], ['content-type' => ['text/plain']]);

    // The header changed too, but only the content counts.
    $I->assertSame(1, $comparison->getBreakingChanges());
  }

  public function isNotCountedForHtmlAndXml(UnitTester $I): void
  {
    $source = (new Source())->setTypeCode(SourceType::HTML_URL->value);
    $first = (new Snapshot())->setSource($source)->setRawData('<html><body><p>a</p><p>b</p></body></html>');
    $second = (new Snapshot())->setSource($source)->setRawData('<html><body><p>a</p></body></html>');
    $comparison = (new ComparisonBuilder())->refreshComparisonData((new Comparison())->setSource($source)->setSnapshot1($first)->setSnapshot2($second));

    $I->assertNull($comparison->getBreakingChanges());
    $I->assertFalse($comparison->isBreaking());
  }

  private function compare(Source $source, array $first, array $second, ?array $firstHeaders = null, ?array $secondHeaders = null): Comparison
  {
    $snapshot = static function (array $data, ?array $headers) use ($source): Snapshot {
      $snapshot = (new Snapshot())->setSource($source)->setRawData(json_encode($data, JSON_PRESERVE_ZERO_FRACTION));
      if ($headers !== null) {
        $snapshot->setStatusCode(200)->setResponseHeaders($headers);
      }

      return $snapshot;
    };

    return (new ComparisonBuilder())->refreshComparisonData((new Comparison())->setSource($source)->setSnapshot1($snapshot($first, $firstHeaders))->setSnapshot2($snapshot($second, $secondHeaders)));
  }
}
