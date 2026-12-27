<?php

declare(strict_types=1);

namespace Tests\Unit\Asset;

use App\Asset\PublicFileVersion;
use Tests\Support\UnitTester;

final class PublicFileVersionCest
{
  public function theAddressFollowsTheContent(UnitTester $I): void
  {
    $directory = sys_get_temp_dir().'/'.uniqid('public-', true);
    mkdir($directory);
    try {
      file_put_contents($directory.'/a.js', 'one');
      $first = (new PublicFileVersion($directory))->applyVersion('a.js');
      $I->assertMatchesRegularExpression('/^a\.js\?v=[0-9a-f]{8}$/', $first);
      $I->assertSame($first, (new PublicFileVersion($directory))->applyVersion('a.js'));

      file_put_contents($directory.'/a.js', 'two');
      $I->assertNotSame($first, (new PublicFileVersion($directory))->applyVersion('a.js'));
      $I->assertSame('missing.js', (new PublicFileVersion($directory))->applyVersion('missing.js'));
    } finally {
      unlink($directory.'/a.js');
      rmdir($directory);
    }
  }
}
