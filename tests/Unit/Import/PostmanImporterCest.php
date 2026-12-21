<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Entity\SourceType;
use App\Import\CollectionImporter;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;
use Tests\Support\UnitTester;

/**
 * A Postman collection v2.1 read into a collection: folders on three levels,
 * variables, authorizations, path variables and bodies.
 */
final class PostmanImporterCest
{
  private const COLLECTION = <<<'JSON'
    {
      "info": {"_postman_id": "1", "name": "Shop", "description": "The shop API", "schema": "https://schema.getpostman.com/json/collection/v2.1.0/collection.json"},
      "auth": {"type": "bearer", "bearer": [{"key": "token", "value": "{{token}}", "type": "string"}]},
      "variable": [{"key": "baseUrl", "value": "https://shop.example.test"}, {"key": "token", "value": ""}, {"key": "bad name", "value": "x"}],
      "item": [
        {"name": "Orders", "item": [
          {"name": "v2", "item": [
            {"name": "deep", "item": [
              {"name": "deeper", "item": [
                {"name": "Get order", "request": {
                  "method": "GET",
                  "header": [{"key": "Accept", "value": "application/xml"}, {"key": "X-Off", "value": "1", "disabled": true}],
                  "url": {"raw": "{{baseUrl}}/orders/:id?expand=lines", "variable": [{"key": "id", "value": "7"}]}
                }}
              ]}
            ]}
          ]},
          {"name": "Create order", "request": {"method": "POST", "url": "{{baseUrl}}/orders", "body": {"mode": "raw", "raw": "{\"qty\": 1}", "options": {"raw": {"language": "json"}}}}}
        ]},
        {"name": "Status", "request": {
          "method": "GET",
          "auth": {"type": "apikey", "apikey": [{"key": "key", "value": "api_key"}, {"key": "value", "value": "secret"}, {"key": "in", "value": "query"}]},
          "url": {"host": ["status", "example", "test"], "path": ["v1", ":region"], "variable": [{"key": "region"}]}
        }},
        {"name": "Login", "request": {"method": "POST", "auth": {"type": "basic", "basic": [{"key": "username", "value": "me"}, {"key": "password", "value": "pw"}]}, "url": "shop.example.test/login",
          "body": {"mode": "urlencoded", "urlencoded": [{"key": "a b", "value": "1&2"}, {"key": "off", "value": "x", "disabled": true}]}}}
      ]
    }
    JSON;

  public function readsRequestsIntoSources(UnitTester $I): void
  {
    $collection = $this->importer()->read(self::COLLECTION);

    $I->assertSame(['postman', 'Shop', 'The shop API'], [$collection->format, $collection->name, $collection->description]);
    $I->assertSame(2, $collection->skipped, 'Both POST requests are left out.');
    $I->assertSame(['baseUrl' => 'https://shop.example.test', 'token' => '', 'region' => ''], $collection->variables, 'Invalid names are dropped.');
    $I->assertCount(2, $collection->sources);

    [$order, $status] = $collection->sources;
    $I->assertSame(['Get order', 'GET', '{{baseUrl}}/orders/7?expand=lines', SourceType::XML_URL], [$order->label, $order->method, $order->url, $order->type]);
    $I->assertSame(['Orders', 'v2', 'deep'], $order->folder, 'Deeper folders go into the third level.');
    $I->assertSame(['Accept' => 'application/xml', 'Authorization' => 'Bearer {{token}}'], $order->headers, 'The collection’s authorization applies.');

    $I->assertSame(['https://status.example.test/v1/{{region}}', []], [$status->url, $status->folder]);
    $I->assertSame(['api_key' => 'secret'], $status->query);
    $I->assertSame([], $status->headers);
  }

  public function readsBodiesWhenEveryMethodIsAskedFor(UnitTester $I): void
  {
    $sources = $this->importer()->read(self::COLLECTION, true)->sources;

    $create = $sources[1];
    $I->assertSame(['POST', '{"qty": 1}'], [$create->method, $create->body]);
    $I->assertSame('application/json', $create->headers['Content-Type']);
    $login = $sources[3];
    $I->assertSame('https://shop.example.test/login', $login->url, 'A URL without scheme gets HTTPS.');
    $I->assertSame('a%20b=1%262', $login->body);
    $I->assertSame(['Authorization' => 'Basic '.base64_encode('me:pw'), 'Content-Type' => 'application/x-www-form-urlencoded'], $login->headers);
  }

  private function importer(): CollectionImporter
  {
    return new CollectionImporter(Stub::makeEmpty(EntityManagerInterface::class));
  }
}
