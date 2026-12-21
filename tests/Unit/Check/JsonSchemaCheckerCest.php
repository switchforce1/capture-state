<?php

declare(strict_types=1);

namespace Tests\Unit\Check;

use App\Check\CheckedCapture;
use App\Check\CheckRule;
use App\Check\ContentChecker;
use App\Check\JsonSchemaChecker;
use Tests\Support\UnitTester;

/**
 * The verification "conforms to the JSON schema": the rule's schema or the
 * source's one, the first error with its path, and schemas that cannot be used.
 */
final class JsonSchemaCheckerCest
{
  private const SCHEMA = '{"type": "object", "required": ["id", "items"], "properties": {"id": {"type": "integer"}, "items": {"type": "array", "items": {"$ref": "#/$defs/item"}}}, "$defs": {"item": {"type": "object", "required": ["price"], "properties": {"price": {"type": "number", "minimum": 0}}}}}';

  public function checksTheContentOfACapture(UnitTester $I): void
  {
    $checker = new ContentChecker();
    $rule = CheckRule::normalize(['kind' => 'schema', 'value' => self::SCHEMA]);
    $valid = '{"id": 3, "items": [{"price": 2.5}]}';
    $invalid = '{"id": 3, "items": [{"price": 2.5}, {"price": -1}]}';

    $I->assertSame(['passed' => true, 'actual' => null], $checker->checkCapture($rule, new CheckedCapture(200, [], json_decode($valid, true), $valid)));
    $result = $checker->checkCapture($rule, new CheckedCapture(200, [], json_decode($invalid, true), $invalid));
    $I->assertFalse($result['passed']);
    $I->assertStringStartsWith('/items/1/price: ', (string) $result['actual']);
  }

  public function usesTheSchemaOfTheSourceWhenTheRuleHasNone(UnitTester $I): void
  {
    $checker = new ContentChecker();
    $rule = CheckRule::normalize(['kind' => 'schema', 'value' => '  ']);
    $I->assertNull($rule['value']);
    $I->assertNull(CheckRule::problem($rule));

    $I->assertTrue($checker->checkCapture($rule, new CheckedCapture(200, [], ['id' => 1, 'items' => []], null, self::SCHEMA))['passed']);
    $I->assertSame(
      ['passed' => false, 'actual' => null, 'reason' => 'error.check_schema_missing'],
      $checker->checkCapture($rule, new CheckedCapture(200, [], ['id' => 1])),
    );
  }

  public function anEmptyObjectStaysAnObject(UnitTester $I): void
  {
    $schema = '{"properties": {"meta": {"type": "object"}}}';
    $raw = '{"meta": {}}';

    $I->assertTrue((new JsonSchemaChecker())->check(JsonSchemaChecker::data($raw, json_decode($raw, true)), $schema)['passed']);
    // From the parsed data alone, {} reads as an empty list.
    $I->assertFalse((new JsonSchemaChecker())->check(JsonSchemaChecker::data(null, json_decode($raw, true)), $schema)['passed']);
  }

  public function refusesSchemasThatCannotBeUsed(UnitTester $I): void
  {
    $problem = static fn (string $value): ?string => CheckRule::problem(CheckRule::normalize(['kind' => 'schema', 'value' => $value]));

    $I->assertNull($problem(self::SCHEMA));
    $I->assertNull($problem('true'));
    $I->assertSame('error.check_schema_invalid_json', $problem('{"type": '));
    $I->assertSame('error.check_schema_not_object', $problem('[1, 2]'));
    $I->assertSame('error.check_schema_unusable', $problem('{"type": 12}'));
    $I->assertSame('error.check_schema_too_long', $problem('{"description": "'.str_repeat('x', JsonSchemaChecker::MAX_LENGTH).'"}'));
  }

  public function loadsNothingOutsideTheSchema(UnitTester $I): void
  {
    $checker = new ContentChecker();
    foreach (['{"$ref": "https://example.test/schema.json"}', '{"$ref": "file:///etc/passwd"}', '{"$ref": "#/$defs/missing"}'] as $schema) {
      $result = $checker->checkCapture(CheckRule::normalize(['kind' => 'schema', 'value' => $schema]), new CheckedCapture(200, [], ['a' => 1]));
      $I->assertFalse($result['passed'], $schema);
      $I->assertSame('error.check_schema_unusable', $result['reason'] ?? null, $schema);
    }
  }
}
