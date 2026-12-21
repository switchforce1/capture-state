<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\SnapshotBuilder;
use App\Entity\Source;
use App\Factory\SnapshotFactory;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

final class SnapshotBuilderCest
{
    public function passesConfiguredRequestOptionsToHttpClient(UnitTester $I): void
    {
        $request = null;
        $client = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$request): MockResponse {
            $request = [$method, $url, $options];

            return new MockResponse('{"ok":true}');
        });
        $source = (new Source())
            ->setLabel('Example')
            ->setUrl('https://example.test/data')
            ->setMethod('POST')
            ->setHeaders('{"Accept":"application/json"}')
            ->setCookies('{"session":"token"}')
            ->setQuery('{"page":1}')
            ->setBody('payload')
            ->setOptions('{"auth_bearer":"secret"}');

        $snapshot = (new SnapshotBuilder($client, new SnapshotFactory()))->buildSnapshot($source);

        $I->assertSame('POST', $request[0]);
        $I->assertSame('https://example.test/data?page=1', $request[1]);
        $I->assertSame(['page' => 1], $request[2]['query']);
        $I->assertSame('payload', $request[2]['body']);
        $I->assertContains('Accept: application/json', $request[2]['headers']);
        $I->assertContains('Cookie: session=token', $request[2]['headers']);
        $I->assertContains('Authorization: Bearer secret', $request[2]['headers']);
        $I->assertSame(['ok' => true], $snapshot->getData());
    }

    public function capturesXmlWithDefaultAcceptHeader(UnitTester $I): void
    {
        $headers = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers): MockResponse {
            $headers = $options['headers'];

            return new MockResponse('<catalog><item id="1"/></catalog>');
        });
        $source = (new Source())
            ->setLabel('Catalogue')
            ->setUrl('https://example.test/catalog.xml')
            ->setTypeCode('XML_URL');

        $snapshot = (new SnapshotBuilder($client, new SnapshotFactory()))->buildSnapshot($source);

        $I->assertContains('Accept: application/xml, text/xml;q=0.9', $headers);
        $I->assertSame('<catalog><item id="1"/></catalog>', $snapshot->getRawData());
        $I->assertSame(['catalog' => ['item[1]' => ['@id' => '1']]], $snapshot->getData());
    }

    public function keepsConfiguredAcceptHeaderLine(UnitTester $I): void
    {
        $headers = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers): MockResponse {
            $headers = $options['headers'];

            return new MockResponse('<p>ok</p>');
        });
        $source = (new Source())
            ->setLabel('Page')
            ->setUrl('https://example.test/')
            ->setTypeCode('HTML_URL')
            ->setOptions('{"headers":["accept: text/plain"]}');

        (new SnapshotBuilder($client, new SnapshotFactory()))->buildSnapshot($source);

        $I->assertSame(['accept: text/plain'], array_values(array_filter(
            $headers,
            static fn (string $header): bool => str_starts_with(strtolower($header), 'accept:'),
        )));
    }

    public function rejectsInvalidJsonRequestOptions(UnitTester $I): void
    {
        $source = (new Source())
            ->setLabel('Example')
            ->setUrl('https://example.test/data')
            ->setHeaders('{invalid');

        $I->expectThrowable(
            \RuntimeException::class,
            fn () => (new SnapshotBuilder(
                new MockHttpClient(new MockResponse('{}')),
                new SnapshotFactory(),
            ))->buildSnapshot($source),
        );
    }

    public function recordsStatusAndHeadersOfEveryResponse(UnitTester $I): void
    {
        $client = new MockHttpClient(new MockResponse('{"error":"gone"}', [
            'http_code' => 503,
            'response_headers' => ['Content-Type: application/json', 'X-Version: 2', 'X-Version: 3'],
        ]));
        $source = (new Source())->setLabel('Example')->setUrl('https://example.test/data');

        $snapshot = (new SnapshotBuilder($client, new SnapshotFactory()))->buildSnapshot($source);

        $I->assertSame(503, $snapshot->getStatusCode());
        $I->assertSame(['content-type' => ['application/json'], 'x-version' => ['2', '3']], $snapshot->getResponseHeaders());
        $I->assertSame('{"error":"gone"}', $snapshot->getRawData());
        $I->assertSame(['error' => 'gone'], $snapshot->getData());
    }

    public function recordsTheResponseTimeAndSize(UnitTester $I): void
    {
        $client = new MockHttpClient(new MockResponse('{"name":"café"}', ['total_time' => 0.2345]));
        $source = (new Source())->setLabel('Example')->setUrl('https://example.test/data');

        $snapshot = (new SnapshotBuilder($client, new SnapshotFactory()))->buildSnapshot($source);

        $I->assertSame(235, $snapshot->getDurationMs());
        // Bytes, not characters.
        $I->assertSame(16, $snapshot->getSize());
    }
}
