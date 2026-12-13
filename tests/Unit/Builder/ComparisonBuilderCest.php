<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\ComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use Tests\Support\UnitTester;

final class ComparisonBuilderCest
{
    public function refreshComparisonDataBuildsBothDirections(UnitTester $I): void
    {
        $firstSnapshot = (new Snapshot())->setData([
            'name' => 'before',
            'nested' => ['value' => 1],
        ]);
        $secondSnapshot = (new Snapshot())->setData([
            'name' => 'after',
            'nested' => ['value' => 2],
        ]);
        $comparison = (new Comparison())
            ->setSnapshot1($firstSnapshot)
            ->setSnapshot2($secondSnapshot);

        (new ComparisonBuilder())->refreshComparisonData($comparison);

        $I->assertSame([
            'snapshot1' => ['name' => 'before', 'nested' => ['value' => 1]],
            'snapshot2' => ['name' => 'after', 'nested' => ['value' => 2]],
        ], json_decode($comparison->getMainData(), true));
        $I->assertSame([
            'snapshot2' => ['name' => 'after', 'nested' => ['value' => 2]],
            'snapshot1' => ['name' => 'before', 'nested' => ['value' => 1]],
        ], json_decode($comparison->getRevertData(), true));
    }

    public function comparesXmlCapturesByElementPath(UnitTester $I): void
    {
        $source = (new Source())->setTypeCode('XML_URL');
        $comparison = (new Comparison())
            ->setSnapshot1((new Snapshot())->setSource($source)->setRawData('<catalog><item id="1"><price>12</price></item></catalog>'))
            ->setSnapshot2((new Snapshot())->setSource($source)->setRawData('<catalog><item id="1"><price>15</price></item><item id="2"/></catalog>'));

        $builder = new ComparisonBuilder();
        $builder->refreshComparisonData($comparison);

        $I->assertSame([
            'snapshot1' => ['catalog' => ['item[1]' => ['price[1]' => ['#text' => '12']]]],
            'snapshot2' => ['catalog' => ['item[1]' => ['price[1]' => ['#text' => '15']], 'item[2]' => ['@id' => '2']]],
        ], json_decode($comparison->getMainData(), true));
        $file = $builder->captureFiles($comparison)[0];
        $I->assertSame(['snapshot1.xml', 'application/xml', '<catalog><item id="1"><price>12</price></item></catalog>'], [$file->name, $file->mediaType, $file->content]);
    }

    public function rejectsUnreadableHtmlOrXmlCaptures(UnitTester $I): void
    {
        $source = (new Source())->setTypeCode('XML_URL');
        $comparison = (new Comparison())
            ->setSnapshot1((new Snapshot())->setSource($source)->setRawData('<a><b></a>'))
            ->setSnapshot2((new Snapshot())->setSource($source)->setRawData('<a/>'));

        $I->expectThrowable(\JsonException::class, fn () => (new ComparisonBuilder())->refreshComparisonData($comparison));
    }

    public function refreshComparisonDataIncludesBothDirections(UnitTester $I): void
    {
        $firstSnapshot = (new Snapshot())->setData([
            'product' => ['sku' => '119112'],
        ]);
        $secondSnapshot = (new Snapshot())->setData([]);
        $comparison = (new Comparison())
            ->setSnapshot1($firstSnapshot)
            ->setSnapshot2($secondSnapshot);

        (new ComparisonBuilder())->refreshComparisonData($comparison);

        $I->assertSame([
            'snapshot1' => ['product' => ['sku' => '119112']],
            'snapshot2' => [],
        ], json_decode($comparison->getMainData(), true));
        $I->assertSame([
            'snapshot2' => [],
            'snapshot1' => ['product' => ['sku' => '119112']],
        ], json_decode($comparison->getRevertData(), true));
    }

    public function refreshComparisonDataKeepsNestedDataIntact(UnitTester $I): void
    {
        $firstData = ['changedBranch' => ['value' => 3]];
        $secondData = ['changedBranch' => ['value' => 4]];

        $firstSnapshot = (new Snapshot())->setData($firstData);
        $secondSnapshot = (new Snapshot())->setData($secondData);
        $comparison = (new Comparison())
            ->setSnapshot1($firstSnapshot)
            ->setSnapshot2($secondSnapshot);

        (new ComparisonBuilder())->refreshComparisonData($comparison);

        $I->assertSame([
            'snapshot1' => $firstData,
            'snapshot2' => $secondData,
        ], json_decode($comparison->getMainData(), true));
    }

    public function detectsDeepTypedChangesAndMissingNull(UnitTester $I): void
    {
        $before = ['stock' => 1, 'removed' => null];
        $after = ['stock' => '1', 'added' => null];
        for ($i = 0; $i < 15; ++$i) {
            $before = ['nested' => $before];
            $after = ['nested' => $after];
        }

        $comparison = (new Comparison())
            ->setSnapshot1((new Snapshot())->setData($before))
            ->setSnapshot2((new Snapshot())->setData($after));
        (new ComparisonBuilder())->refreshComparisonData($comparison);
        $I->assertSame(['snapshot1' => $before, 'snapshot2' => $after], json_decode($comparison->getMainData(), true));
        $I->assertSame(['snapshot2' => $after, 'snapshot1' => $before], json_decode($comparison->getRevertData(), true));
    }

    public function distinguishesEmptyObjectFromEmptyList(UnitTester $I): void
    {
        $comparison = (new Comparison())
            ->setSnapshot1((new Snapshot())->setRawData('{}'))
            ->setSnapshot2((new Snapshot())->setRawData('[]'));
        (new ComparisonBuilder())->refreshComparisonData($comparison);
        $I->assertSame('{"snapshot1":{},"snapshot2":[]}', $comparison->getMainData());
    }

    public function comparesStatusAndStableHeaders(UnitTester $I): void
    {
        $comparison = (new Comparison())
            ->setSnapshot1((new Snapshot())->setRawData('{"a":1}')->setStatusCode(200)->setResponseHeaders([
                'cache-control' => ['max-age=60'],
                'date' => ['Mon, 14 Dec 2026 10:00:00 GMT'],
                'content-type' => ['application/json'],
            ]))
            ->setSnapshot2((new Snapshot())->setRawData('{"a":1}')->setStatusCode(404)->setResponseHeaders([
                'cache-control' => ['no-store'],
                'date' => ['Mon, 14 Dec 2026 11:00:00 GMT'],
                'content-type' => ['application/json'],
            ]));

        $builder = new ComparisonBuilder();
        $builder->refreshComparisonData($comparison);

        $I->assertSame([
            'snapshot1' => ['status' => 200, 'headers' => ['cache-control' => 'max-age=60']],
            'snapshot2' => ['status' => 404, 'headers' => ['cache-control' => 'no-store']],
        ], json_decode($comparison->getMainData(), true));

        $files = $builder->captureFiles($comparison);
        $I->assertSame('responses.json', $files[2]->name);
        $I->assertSame([
            'snapshot1' => ['status' => 200, 'headers' => ['cache-control' => 'max-age=60', 'content-type' => 'application/json']],
            'snapshot2' => ['status' => 404, 'headers' => ['cache-control' => 'no-store', 'content-type' => 'application/json']],
        ], json_decode($files[2]->content, true));
    }

    public function ignoresVolatileHeadersAndComparesErrorPagesAsText(UnitTester $I): void
    {
        $comparison = (new Comparison())
            ->setSnapshot1((new Snapshot())->setRawData('{"a":1}')->setStatusCode(200)->setResponseHeaders(['date' => ['1']]))
            ->setSnapshot2((new Snapshot())->setRawData('<h1>Error</h1>')->setStatusCode(500)->setResponseHeaders(['date' => ['2']]));

        (new ComparisonBuilder())->refreshComparisonData($comparison);

        $I->assertSame([
            'snapshot1' => ['status' => 200, 'content' => ['a' => 1]],
            'snapshot2' => ['status' => 500, 'content' => '<h1>Error</h1>'],
        ], json_decode($comparison->getMainData(), true));
    }

    public function comparesContentAloneWhenAResponseWasNotRecorded(UnitTester $I): void
    {
        $comparison = (new Comparison())
            ->setSnapshot1((new Snapshot())->setRawData('{"a":1}'))
            ->setSnapshot2((new Snapshot())->setRawData('{"a":1}')->setStatusCode(500));

        (new ComparisonBuilder())->refreshComparisonData($comparison);

        $I->assertSame('[]', $comparison->getMainData());
    }
}
