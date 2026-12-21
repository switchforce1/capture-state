<?php

declare(strict_types=1);

namespace Tests\Unit\Check;

use App\Ai\AiComparison;
use App\Ai\AiContentVerifier;
use App\Ai\AiProvider;
use App\Check\CheckRule;
use App\Check\CheckedCapture;
use App\Check\ContentChecker;
use App\Translation\UserMessageException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

final class ContentCheckerCest
{
  private const DATA = [
    'data' => ['items' => [['status' => 'ok', 'price' => 12.5], ['status' => 'ko', 'price' => 0]], 'empty' => null, 'tags' => ['a', 'b']],
    'html' => ['body[1]' => ['h1[1]' => ['#text' => 'Bienvenue', '@id' => 'title']]],
    'a.b' => true,
  ];

  public function followsJsonAndMarkupPaths(UnitTester $I): void
  {
    $checker = new ContentChecker();
    $I->assertSame([true, 'ok'], $checker->resolve(self::DATA, 'data.items[0].status'));
    $I->assertSame([true, 0], $checker->resolve(self::DATA, '$.data.items[1].price'));
    $I->assertSame([true, 'Bienvenue'], $checker->resolve(self::DATA, 'html.body[1].h1[1].#text'));
    $I->assertSame([true, true], $checker->resolve(self::DATA, 'a.b'));
    $I->assertSame([true, null], $checker->resolve(self::DATA, 'data.empty'));
    $I->assertSame([false, null], $checker->resolve(self::DATA, 'data.items[2].status'));
    $I->assertSame([false, null], $checker->resolve(self::DATA, 'data.unknown'));
  }

  public function evaluatesEveryOperator(UnitTester $I): void
  {
    $checker = new ContentChecker();
    $passes = fn (string $path, string $operator, ?string $value = null): bool => $checker->check(
      CheckRule::normalize(['kind' => 'path', 'path' => $path, 'operator' => $operator, 'value' => $value]),
      self::DATA,
    )['passed'];

    $I->assertTrue($passes('data.empty', 'exists'));
    $I->assertTrue($passes('data.unknown', 'missing'));
    $I->assertTrue($passes('data.items[0].price', 'equals', '12.50'));
    $I->assertTrue($passes('data.empty', 'equals', 'null'));
    $I->assertTrue($passes('data.items[1].status', 'not_equals', 'ok'));
    $I->assertTrue($passes('data.tags', 'contains', 'b'));
    $I->assertTrue($passes('html.body[1].h1[1].#text', 'contains', 'venue'));
    $I->assertTrue($passes('html.body[1].h1[1].#text', 'not_contains', 'Adieu'));
    $I->assertTrue($passes('data.items[0].status', 'matches', '^o.$'));
    $I->assertTrue($passes('data.items[0].price', 'gte', '10'));
    $I->assertTrue($passes('data.items[1].price', 'lte', '0'));
    $I->assertFalse($passes('data.items[1].price', 'gte', '1'));
    $I->assertFalse($passes('data.unknown', 'not_equals', 'x'), 'A missing value fails every comparison.');
    $I->assertFalse($passes('data.tags', 'gte', '1'));
    $I->assertSame(['passed' => false, 'actual' => 'ko'], $checker->check(CheckRule::normalize(['path' => 'data.items[1].status', 'operator' => 'equals', 'value' => 'ok']), self::DATA));
  }

  public function reportsTheFirstProblemOfARule(UnitTester $I): void
  {
    $problem = static fn (array $rule): ?string => CheckRule::problem(CheckRule::normalize($rule));
    $I->assertNull($problem(['path' => 'a', 'operator' => 'exists', 'value' => 'ignored']));
    $I->assertSame('error.check_path_required', $problem(['operator' => 'exists']));
    $I->assertSame('error.check_operator_required', $problem(['path' => 'a', 'operator' => 'between']));
    $I->assertSame('error.check_value_required', $problem(['path' => 'a', 'operator' => 'equals', 'value' => ' ']));
    $I->assertSame('error.check_number_required', $problem(['path' => 'a', 'operator' => 'gte', 'value' => 'ten']));
    $I->assertSame('error.check_invalid_pattern', $problem(['path' => 'a', 'operator' => 'matches', 'value' => '(']));
    $I->assertSame('error.check_ai_rule_required', $problem(['kind' => 'ai', 'path' => 'a']));
    $I->assertSame(
      ['kind' => 'ai', 'target' => null, 'path' => null, 'operator' => null, 'value' => 'Prix positif', 'connector' => null],
      CheckRule::normalize(['kind' => 'ai', 'path' => 'a', 'operator' => 'gte', 'value' => ' Prix positif ']),
    );
    $I->assertSame(7, CheckRule::normalize(['kind' => 'ai', 'value' => 'x', 'connector' => '7'])['connector']);
    $I->assertNull(CheckRule::normalize(['kind' => 'ai', 'value' => 'x', 'connector' => 'other'])['connector']);

    $I->assertSame('error.check_js_code_required', $problem(['kind' => 'js', 'value' => "  \n "]));
    $I->assertSame('error.check_code_too_long', $problem(['kind' => 'js', 'value' => str_repeat('x', CheckRule::MAX_CODE_LENGTH + 1)]));
    $I->assertNull($problem(['kind' => 'js', 'value' => str_repeat('x', CheckRule::MAX_LENGTH + 1)]), 'Code may be longer than a value.');
    $I->assertSame("if (status) {\n  return true;\n}", CheckRule::normalize(['kind' => 'js', 'value' => "\r\nif (status) {\r\n  return true;\r\n}\n"])['value'], 'The code keeps its indentation.');

    $I->assertNull($problem(['target' => 'status', 'operator' => 'equals', 'value' => '200']));
    $I->assertNull(CheckRule::normalize(['target' => 'status', 'path' => 'ignored', 'operator' => 'exists'])['path']);
    $I->assertSame('error.check_header_required', $problem(['target' => 'header', 'operator' => 'exists']));
    $I->assertSame('error.check_header_invalid', $problem(['target' => 'header', 'path' => 'content type', 'operator' => 'exists']));
    $I->assertSame('content', CheckRule::normalize(['path' => 'a', 'target' => 'body'])['target'], 'An unknown target reads as the content.');
  }

  public function checksTheHttpStatusAndHeaders(UnitTester $I): void
  {
    $checker = new ContentChecker();
    $capture = new CheckedCapture(404, ['content-type' => ['application/json; charset=utf-8'], 'vary' => ['Accept', 'Origin']], self::DATA);
    $passes = fn (array $rule): bool => $checker->checkCapture(CheckRule::normalize($rule), $capture)['passed'];

    $I->assertTrue($passes(['target' => 'status', 'operator' => 'equals', 'value' => '404']));
    $I->assertTrue($passes(['target' => 'status', 'operator' => 'gte', 'value' => '400']));
    $I->assertFalse($passes(['target' => 'status', 'operator' => 'lte', 'value' => '299']));
    $I->assertTrue($passes(['target' => 'status', 'operator' => 'matches', 'value' => '^4\d\d$']));
    $I->assertTrue($passes(['target' => 'header', 'path' => 'Content-Type', 'operator' => 'contains', 'value' => 'json']));
    $I->assertTrue($passes(['target' => 'header', 'path' => 'vary', 'operator' => 'equals', 'value' => 'Accept, Origin']));
    $I->assertTrue($passes(['target' => 'header', 'path' => 'x-missing', 'operator' => 'missing']));
    $I->assertFalse($passes(['target' => 'header', 'path' => 'x-missing', 'operator' => 'not_equals', 'value' => 'x']));
    $I->assertTrue($passes(['path' => 'data.items[0].status', 'operator' => 'equals', 'value' => 'ok']), 'Rules saved without a target check the content.');
    $I->assertSame(['passed' => false, 'actual' => '404'], $checker->checkCapture(CheckRule::normalize(['target' => 'status', 'operator' => 'equals', 'value' => '200']), $capture));

    $unknown = new CheckedCapture(null, [], null);
    $I->assertTrue($checker->checkCapture(CheckRule::normalize(['target' => 'status', 'operator' => 'missing']), $unknown)['passed'], 'Captures taken before statuses were recorded have none.');
  }

  public function checksTheResponseTimeAndSize(UnitTester $I): void
  {
    $checker = new ContentChecker();
    $capture = new CheckedCapture(200, [], self::DATA, durationMs: 420, size: 2048);
    $result = fn (array $rule): array => $checker->checkCapture(CheckRule::normalize($rule), $capture);

    $I->assertSame(['passed' => true, 'actual' => '420'], $result(['target' => 'duration', 'operator' => 'lte', 'value' => '500']));
    $I->assertSame(['passed' => false, 'actual' => '420'], $result(['target' => 'duration', 'operator' => 'lte', 'value' => '300']));
    $I->assertTrue($result(['target' => 'size', 'operator' => 'gte', 'value' => '1024'])['passed']);
    $I->assertFalse($result(['target' => 'size', 'operator' => 'lte', 'value' => '1000'])['passed']);
    // No path for a measure, whatever the form sent.
    $I->assertNull(CheckRule::normalize(['target' => 'duration', 'path' => 'data', 'operator' => 'lte', 'value' => '500'])['path']);
    $I->assertNull(CheckRule::problem(CheckRule::normalize(['target' => 'duration', 'operator' => 'lte', 'value' => '500'])));
    $I->assertSame('error.check_number_required', CheckRule::problem(CheckRule::normalize(['target' => 'duration', 'operator' => 'lte', 'value' => 'fast'])));
    // Captures taken before they were measured have neither.
    $I->assertFalse($checker->checkCapture(CheckRule::normalize(['target' => 'duration', 'operator' => 'lte', 'value' => '500']), new CheckedCapture(200, [], null))['passed']);
  }

  public function keepsPrivateHeadersFromTheAi(UnitTester $I): void
  {
    $capture = new CheckedCapture(200, ['set-cookie' => ['session=secret'], 'content-type' => ['text/html']], ['a' => 1]);

    $I->assertSame(
      '{"status":200,"headers":{"content-type":["text/html"]},"content":{"a":1}}',
      json_encode($capture->forAi(), JSON_UNESCAPED_SLASHES),
    );
    $I->assertSame('{"status":200,"headers":{},"content":null}', json_encode(new CheckedCapture(200, [], null)->toArray()));
  }

  public function readsTheAiVerdictOfEachRule(UnitTester $I): void
  {
    $sent = null;
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
      $sent = json_decode($options['body'], true);

      return new MockResponse(json_encode(['choices' => [['message' => ['content' => "```json\n{\"results\":[{\"rule\":1,\"passed\":true,\"reason\":\"Tous positifs\"}]}\n```"]]]]));
    });
    $verifier = new AiContentVerifier(new AiComparison($client));

    $results = $verifier->verify(AiProvider::from('openai'), 'model', 'key', ['Prix positifs', 'Pas de doublon'], ['price' => 3], 'fr');

    $I->assertSame([['passed' => true, 'reason' => 'Tous positifs'], ['passed' => false, 'reason' => null]], $results);
    $I->assertSame(['rules' => ['1' => 'Prix positifs', '2' => 'Pas de doublon'], 'capture' => ['price' => 3]], json_decode($sent['messages'][1]['content'], true));

    $unreadable = new AiContentVerifier(new AiComparison(new MockHttpClient(new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Je ne sais pas']]]])))));
    $I->expectThrowable(UserMessageException::class, static fn () => $unreadable->verify(AiProvider::from('openai'), 'model', 'key', ['Règle'], [], 'fr'));
  }
}
