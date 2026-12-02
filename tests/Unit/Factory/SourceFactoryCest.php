<?php

declare(strict_types=1);

namespace Tests\Unit\Factory;

use App\Entity\Source;
use App\Entity\Tag;
use App\Factory\SourceFactory;
use Tests\Support\UnitTester;

final class SourceFactoryCest
{
    public function duplicatesSourceConfiguration(UnitTester $I): void
    {
        $tag = (new Tag())->setLabel('Important');
        $source = (new Source())
            ->setLabel('Products')
            ->setTypeCode('JSON_URL')
            ->setUrl('https://example.test/products')
            ->setMethod('POST')
            ->setHeaders('{"Accept":"application/json"}')
            ->setCookies('{"session":"token"}')
            ->setQuery('{"page":1}')
            ->setBody('payload')
            ->setOptions('{"auth_bearer":"secret"}')
            ->addTag($tag);

        $duplicate = (new SourceFactory())->duplicate($source);

        $I->assertSame('Copy of Products', $duplicate->getLabel());
        $I->assertSame($source->getUrl(), $duplicate->getUrl());
        $I->assertSame($source->getMethod(), $duplicate->getMethod());
        $I->assertSame($source->getHeaders(), $duplicate->getHeaders());
        $I->assertSame($source->getCookies(), $duplicate->getCookies());
        $I->assertSame($source->getQuery(), $duplicate->getQuery());
        $I->assertSame($source->getBody(), $duplicate->getBody());
        $I->assertSame($source->getOptions(), $duplicate->getOptions());
        $I->assertTrue($duplicate->getTags()->contains($tag));
        $I->assertNotSame($source, $duplicate);
    }
}
