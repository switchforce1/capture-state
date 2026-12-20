<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\ComparisonBuilder;
use App\Comparison\ChangedPaths;
use App\Comparison\ComparisonRules;
use App\Comparison\RulePath;
use App\Comparison\RulesSyntaxException;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use Tests\Support\UnitTester;

/**
 * Comparison rules: ignored paths, tolerances and lists without order leave only
 * the significant differences in a comparison.
 */
final class ComparisonRulesCest
{
  public function readsAndWritesRulesAsText(UnitTester $I): void
  {
    $text = "# volatile\nignore data.meta.generatedAt\nIGNORER items[*].updatedAt\nnumber items[*].price 1%\nnombre total 0,5\ndate **.updatedAt 300\nunordered items id\nsans-ordre tags\nignore @headers.X-Request-Id";
    $rules = ComparisonRules::fromText($text);

    $I->assertSame(
      "ignore data.meta.generatedAt\nignore items[*].updatedAt\nnumber items[*].price 1%\nnumber total 0.5\ndate **.updatedAt 5m\nunordered items id\nunordered tags\nignore @headers.X-Request-Id",
      $rules->toText(),
    );
    // Stored, then read back the same.
    $I->assertSame($rules->toText(), ComparisonRules::fromArrays(json_decode(json_encode($rules->toArray()), true))->toText());

    foreach ([
      "ignore a\nfrobnicate b" => ['comparison_rules.error.kind', 2],
      'ignore' => ['comparison_rules.error.ignore', 1],
      'number price ten' => ['comparison_rules.error.number', 1],
      'date at 5 minutes' => ['comparison_rules.error.date', 1],
      'ignore a..b' => ['comparison_rules.error.path', 1],
      'ignore @body.x' => ['comparison_rules.error.path', 1],
      'unordered items a b' => ['comparison_rules.error.unordered', 1],
    ] as $input => [$key, $line]) {
      try {
        ComparisonRules::fromText($input);
        $I->fail("Accepted: $input");
      } catch (RulesSyntaxException $exception) {
        $I->assertSame([$key, $line], [$exception->getMessage(), $exception->ruleLine], $input);
      }
    }
  }

  public function matchesPathsWithWildcards(UnitTester $I): void
  {
    $I->assertTrue(RulePath::parse('items[*].updatedAt')->matches(['content', 'items', '3', 'updatedAt']));
    $I->assertTrue(RulePath::parse('items.*.updatedAt')->matches(['content', 'items', '3', 'updatedAt']));
    $I->assertFalse(RulePath::parse('items[*].updatedAt')->matches(['content', 'items', '3', 'meta', 'updatedAt']));
    $I->assertTrue(RulePath::parse('**.updatedAt')->matches(['content', 'items', '3', 'meta', 'updatedAt']));
    $I->assertTrue(RulePath::parse('**.updatedAt')->matches(['content', 'updatedAt']));
    $I->assertTrue(RulePath::parse('html[1].body[1].div[*]')->matches(['content', 'html', '1', 'body', '1', 'div', '2']));
    $I->assertTrue(RulePath::parse('@headers.X-Request-Id')->matches(['headers', 'x-request-id']));
    $I->assertFalse(RulePath::parse('x-request-id')->matches(['headers', 'x-request-id']));
    $I->assertTrue(RulePath::parse('@status')->matches(['status']));
    $I->assertSame(['div', '2'], RulePath::keySegments('div[2]'));
    $I->assertSame(['id=5'], RulePath::keySegments('[id=5]'));
  }

  public function ignoresPathsAndAppliesTolerances(UnitTester $I): void
  {
    $group = (new SourceGroup())->setComparisonRulesText('ignore meta.generatedAt');
    $source = (new Source())->setSourceGroup($group)
      ->setComparisonRulesText("ignore items[*].requestId\nnumber items[*].price 1%\ndate items[*].updatedAt 5m\nignore @headers.x-trace");
    $comparison = $this->compare($source,
      ['meta' => ['generatedAt' => '2026-12-20T08:00:00Z', 'version' => 1], 'items' => [
        ['id' => 1, 'requestId' => 'a', 'price' => 100.0, 'updatedAt' => '2026-12-20T08:00:00Z'],
        ['id' => 2, 'requestId' => 'b', 'price' => 50, 'updatedAt' => '2026-12-20T08:00:00Z'],
      ]],
      ['meta' => ['generatedAt' => '2026-12-20T09:00:00Z', 'version' => 1], 'items' => [
        ['id' => 1, 'requestId' => 'c', 'price' => 100.9, 'updatedAt' => '2026-12-20T08:04:59Z'],
        ['id' => 2, 'requestId' => 'd', 'price' => 52, 'updatedAt' => '2026-12-20T08:10:00Z'],
      ]],
      ['x-trace' => ['1'], 'content-language' => ['fr']],
      ['x-trace' => ['2'], 'content-language' => ['fr']],
    );

    // Only the second item's price (4 %) and date (10 minutes) are significant.
    $I->assertSame([
      'snapshot1' => ['content' => ['items' => ['1' => ['price' => 50, 'updatedAt' => '2026-12-20T08:00:00Z']]]],
      'snapshot2' => ['content' => ['items' => ['1' => ['price' => 52, 'updatedAt' => '2026-12-20T08:10:00Z']]]],
    ], json_decode($comparison->getMainData(), true));
    // generatedAt, both requestId, the first price, the first date and the header.
    $I->assertSame(6, $comparison->getIgnoredDifferences());
    $I->assertTrue($comparison->isChanged());
    $I->assertSame([
      ['path' => 'items[1].price', 'suggestion' => 'items[*].price'],
      ['path' => 'items[1].updatedAt', 'suggestion' => 'items[*].updatedAt'],
    ], ChangedPaths::of($comparison));

    // Ignoring what is left: nothing changed any more.
    $source->setComparisonRules(ComparisonRules::fromArrays($source->getComparisonRules())->withIgnored(RulePath::parse('items[*]'))->toArray());
    (new ComparisonBuilder())->refreshComparisonData($comparison);
    $I->assertSame([], json_decode($comparison->getMainData(), true));
    $I->assertFalse($comparison->isChanged());
  }

  public function comparesListsWithoutTheirOrder(UnitTester $I): void
  {
    $source = (new Source())->setComparisonRulesText("unordered users id\nunordered tags");
    $comparison = $this->compare($source,
      ['users' => [['id' => 1, 'name' => 'Ada'], ['id' => 2, 'name' => 'Linus'], ['id' => 3, 'name' => 'Grace']], 'tags' => ['a', 'b', 'c']],
      ['users' => [['id' => 3, 'name' => 'Grace'], ['id' => 1, 'name' => 'Ada L.'], ['id' => 4, 'name' => 'Alan']], 'tags' => ['c', 'a', 'd']],
    );

    $I->assertSame([
      'snapshot1' => ['users' => ['[id=1]' => ['name' => 'Ada'], '[id=2]' => ['id' => 2, 'name' => 'Linus']], 'tags' => ['[-1]' => 'b']],
      'snapshot2' => ['users' => ['[id=1]' => ['name' => 'Ada L.'], '[id=4]' => ['id' => 4, 'name' => 'Alan']], 'tags' => ['[+2]' => 'd']],
    ], json_decode($comparison->getMainData(), true));
    $I->assertSame('users[*].name', ChangedPaths::of($comparison)[0]['suggestion']);

    // The same items in another order: no difference.
    $same = $this->compare($source, ['users' => [['id' => 1], ['id' => 2]], 'tags' => ['a', 'b']], ['users' => [['id' => 2], ['id' => 1]], 'tags' => ['b', 'a']]);
    $I->assertFalse($same->isChanged());
    $I->assertSame(0, $same->getIgnoredDifferences());
  }

  public function leavesComparisonsWithoutRulesAsTheyWere(UnitTester $I): void
  {
    $comparison = $this->compare(new Source(), ['items' => ['b', 'a']], ['items' => ['a', 'b']]);

    $I->assertSame(['snapshot1' => ['items' => ['b', 'a']], 'snapshot2' => ['items' => ['a', 'b']]], json_decode($comparison->getMainData(), true));
    $I->assertSame(0, $comparison->getIgnoredDifferences());
    // A rule that no longer reads is left out rather than failing the comparison.
    $I->assertTrue(ComparisonRules::fromArrays([['kind' => 'ignore', 'path' => '..']])->isEmpty());
  }

  /**
   * Two captures of the source; with headers, their response is recorded too.
   *
   * @param array<string, mixed>       $first
   * @param array<string, mixed>       $second
   * @param array<string, list<string>>|null $firstHeaders
   * @param array<string, list<string>>|null $secondHeaders
   */
  private function compare(Source $source, array $first, array $second, ?array $firstHeaders = null, ?array $secondHeaders = null): Comparison
  {
    $snapshot = static function (array $data, ?array $headers) use ($source): Snapshot {
      $snapshot = (new Snapshot())->setSource($source)->setRawData(json_encode($data, JSON_PRESERVE_ZERO_FRACTION));
      if ($headers !== null) {
        $snapshot->setStatusCode(200)->setResponseHeaders($headers);
      }

      return $snapshot;
    };
    $comparison = (new Comparison())->setSource($source)->setSnapshot1($snapshot($first, $firstHeaders))->setSnapshot2($snapshot($second, $secondHeaders));

    return (new ComparisonBuilder())->refreshComparisonData($comparison);
  }
}
