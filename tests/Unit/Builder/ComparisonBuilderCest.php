<?php

declare(strict_types=1);

namespace Tests\Unit\Builder;

use App\Builder\ComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\Snapshot;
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
            'snapshot2' => ['product' => ''],
        ], json_decode($comparison->getMainData(), true));
        $I->assertSame([
            'snapshot2' => ['product' => null],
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
}
