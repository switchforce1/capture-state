<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Check\JsonSchemaChecker;
use App\Entity\SourceType;
use App\Import\CollectionImporter;
use App\Import\ImportedSource;
use App\Translation\UserRuntimeException;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;
use Tests\Support\UnitTester;

/**
 * An OpenAPI 3 document read into a collection: sources, folders, variables,
 * secrets and response schemas; only GET and HEAD unless asked for.
 */
final class OpenApiImporterCest
{
  private const YAML = <<<'YAML'
    openapi: 3.0.3
    info:
      title: Pet Store
      description: "Pets.\nAnd their owners."
    servers:
      - url: https://{region}.example.test/v1
        variables:
          region: { default: eu }
    security:
      - bearerAuth: []
    tags: [{ name: pets }]
    paths:
      /pets:
        get:
          summary: List pets
          tags: [pets]
          parameters:
            - { name: limit, in: query, required: true, schema: { type: integer, example: 20 } }
            - { name: cursor, in: query, schema: { type: string } }
            - { name: X-Tenant, in: header, required: true, schema: { type: string } }
          responses:
            '200':
              description: ok
              content:
                application/json:
                  schema: { type: array, items: { $ref: '#/components/schemas/Pet' } }
        post:
          tags: [pets]
          requestBody:
            content:
              application/json:
                example: { name: Rex }
          responses: { '201': { description: created } }
      /pets/{petId}:
        parameters:
          - $ref: '#/components/parameters/petId'
        get:
          operationId: showPet
          security:
            - apiKey: []
          responses:
            default:
              description: ok
              content:
                application/xml: { schema: { type: object } }
    components:
      parameters:
        petId: { name: petId, in: path, required: true, schema: { type: string }, example: '42' }
      securitySchemes:
        bearerAuth: { type: http, scheme: bearer }
        apiKey: { type: apiKey, in: header, name: X-Api-Key }
      schemas:
        Pet:
          type: object
          required: [id, name]
          properties:
            id: { type: integer, minimum: 1, exclusiveMinimum: false }
            name: { type: string }
            tag: { type: string, nullable: true }
            owner: { $ref: '#/components/schemas/Owner' }
        Owner:
          type: object
          discriminator: { propertyName: kind }
          properties:
            pets: { type: array, items: { $ref: '#/components/schemas/Pet' } }
    YAML;

  public function readsOperationsIntoSources(UnitTester $I): void
  {
    $collection = $this->importer($I)->read(self::YAML);

    $I->assertSame('openapi', $collection->format);
    $I->assertSame('Pet Store', $collection->name);
    $I->assertSame(1, $collection->skipped, 'The POST is left out.');
    $I->assertCount(2, $collection->sources);
    $I->assertSame(['baseUrl' => 'https://eu.example.test/v1', 'X-Tenant' => '', 'petId' => '42'], $collection->variables);
    $I->assertSame(['bearerAuth' => '', 'apiKey' => ''], $collection->secrets);

    [$list, $show] = $collection->sources;
    $I->assertInstanceOf(ImportedSource::class, $list);
    $I->assertSame(['List pets', 'GET', '{{baseUrl}}/pets', SourceType::JSON_URL, ['pets']], [$list->label, $list->method, $list->url, $list->type, $list->folder]);
    $I->assertSame(['limit' => '20'], $list->query, 'Optional parameters are left out.');
    $I->assertSame(['X-Tenant' => '{{X-Tenant}}', 'Authorization' => 'Bearer {{bearerAuth}}'], $list->headers);

    $I->assertSame(['showPet', '{{baseUrl}}/pets/{{petId}}', SourceType::XML_URL, []], [$show->label, $show->url, $show->type, $show->folder]);
    $I->assertSame(['X-Api-Key' => '{{apiKey}}'], $show->headers, 'The security of the operation replaces the document’s.');
    $I->assertNull($show->responseSchema, 'No JSON Schema for XML.');
  }

  public function turnsTheResponseSchemaIntoAJsonSchema(UnitTester $I): void
  {
    $schema = (string) $this->importer($I)->read(self::YAML)->sources[0]->responseSchema;
    $decoded = json_decode($schema, true);

    $I->assertSame(['Pet', 'Owner'], array_keys($decoded['$defs']));
    $I->assertSame(['string', 'null'], $decoded['$defs']['Pet']['properties']['tag']['type']);
    $I->assertArrayNotHasKey('discriminator', $decoded['$defs']['Owner']);
    $I->assertArrayNotHasKey('exclusiveMinimum', $decoded['$defs']['Pet']['properties']['id']);

    $checker = new JsonSchemaChecker();
    $I->assertTrue($checker->check(json_decode('[{"id": 1, "name": "Rex", "tag": null, "owner": {"pets": []}}]'), $schema)['passed']);
    $failed = $checker->check(json_decode('[{"id": 0, "name": "Rex"}]'), $schema);
    $I->assertFalse($failed['passed']);
    $I->assertStringStartsWith('/0/id: ', (string) $failed['actual']);
  }

  public function importsEveryMethodWhenAskedFor(UnitTester $I): void
  {
    $collection = $this->importer($I)->read(self::YAML, true, 'https://staging.example.test/');

    $I->assertSame(0, $collection->skipped);
    $I->assertSame('https://staging.example.test', $collection->variables['baseUrl'], 'The typed URL replaces an absolute server.');
    $post = $collection->sources[1];
    $I->assertSame('POST', $post->method);
    $I->assertSame("{\n    \"name\": \"Rex\"\n}", $post->body);
    $I->assertSame('application/json', $post->headers['Content-Type']);
  }

  public function needsAnAbsoluteServer(UnitTester $I): void
  {
    $document = '{"openapi": "3.1.0", "info": {"title": "T"}, "servers": [{"url": "/api"}], "paths": {"/a": {"get": {"responses": {}}}}}';

    $I->expectThrowable(new UserRuntimeException('import.error.base_url_required'), fn () => $this->importer($I)->read($document));
    $I->assertSame('https://api.example.test/api', $this->importer($I)->read($document, false, 'https://api.example.test')->variables['baseUrl']);
  }

  public function refusesWhatItCannotRead(UnitTester $I): void
  {
    foreach ([
      '{"swagger": "2.0", "info": {}}' => 'import.error.openapi_version',
      '{"hello": "world"}' => 'import.error.unknown_format',
      '[1, 2]' => 'import.error.unreadable',
      "a: [unclosed" => 'import.error.unreadable',
      // Aliases that multiply the values of a small file: the YAML parser stops them.
      "a: &a [x, x, x, x, x, x, x, x, x, x]\nb: &b [*a, *a, *a, *a, *a, *a, *a, *a, *a, *a]\nc: &c [*b, *b, *b, *b, *b, *b, *b, *b, *b, *b]\nd: &d [*c, *c, *c, *c, *c, *c, *c, *c, *c, *c]\ne: &e [*d, *d, *d, *d, *d, *d, *d, *d, *d, *d]\nf: [*e, *e, *e]" => 'import.error.unreadable',
      // A small file with too many values.
      '{"a": ['.str_repeat('0,', 200_000).'0]}' => 'import.error.too_large',
    ] as $content => $key) {
      try {
        $this->importer($I)->read($content);
        $I->fail('Read: '.substr($content, 0, 50));
      } catch (UserRuntimeException $exception) {
        $I->assertSame($key, $exception->getMessage(), substr($content, 0, 50));
      }
    }
  }

  private function importer(UnitTester $I): CollectionImporter
  {
    return new CollectionImporter(Stub::makeEmpty(EntityManagerInterface::class));
  }
}
