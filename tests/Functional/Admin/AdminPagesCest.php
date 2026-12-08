<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use Tests\Support\FunctionalTester;

final class AdminPagesCest
{
    public function adminCrudPagesRequireLogin(FunctionalTester $I): void
    {
        foreach (['/admin/source', '/admin/source/new', '/admin/comparison/1'] as $path) {
            $I->amOnPage($path);
            $I->seeCurrentUrlEquals('/login');
        }
    }
}
