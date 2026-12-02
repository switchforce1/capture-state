<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use Tests\Support\FunctionalTester;

final class AdminPagesCest
{
    public function adminMenuLinksToCrudPages(FunctionalTester $I): void
    {
        $I->amOnPage('/admin');
        $I->seeResponseCodeIs(200);
        $I->seeLink('Sources', '/admin/source');
        $I->seeLink('Comparisons', '/admin/comparison');
    }

    public function sourceCreationPageLoads(FunctionalTester $I): void
    {
        $I->amOnPage('/admin/source/new');
        $I->seeResponseCodeIs(200);
        $I->see('Create Source');
    }

    public function comparisonDetailPageLoads(FunctionalTester $I): void
    {
        $I->amOnPage('/admin/comparison/1');
        $I->seeResponseCodeIs(200);
        $I->see('Refresh compare data');
    }
}
