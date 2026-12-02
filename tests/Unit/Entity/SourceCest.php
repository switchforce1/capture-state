<?php

declare(strict_types=1);

namespace Tests\Unit\Entity;

use App\Entity\Source;
use Tests\Support\UnitTester;

final class SourceCest
{
    public function headerEntriesRoundTripToStoredJson(UnitTester $I): void
    {
        $source = (new Source())->setHeaderEntries([
            ['key' => 'Accept', 'value' => 'application/json'],
            ['key' => 'X-Api-Key', 'value' => 'secret'],
        ]);

        $I->assertSame([
            ['key' => 'Accept', 'value' => 'application/json'],
            ['key' => 'X-Api-Key', 'value' => 'secret'],
        ], $source->getHeaderEntries());
        $I->assertSame(
            '{"Accept":"application\/json","X-Api-Key":"secret"}',
            $source->getHeaders(),
        );
    }

    public function emptyHeaderEntriesClearStoredHeaders(UnitTester $I): void
    {
        $source = (new Source())->setHeaders('{"Accept":"application/json"}');

        $source->setHeaderEntries([]);

        $I->assertNull($source->getHeaders());
        $I->assertSame([], $source->getHeaderEntries());
    }
}
