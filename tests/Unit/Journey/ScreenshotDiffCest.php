<?php

declare(strict_types=1);

namespace Tests\Unit\Journey;

use App\Journey\Visual\ScreenshotDiff;
use Tests\Support\UnitTester;

final class ScreenshotDiffCest
{
  public function identicalScreenshotsDoNotDiffer(UnitTester $I): void
  {
    $shot = self::shot();

    $result = (new ScreenshotDiff())->compare($shot, $shot);

    $I->assertSame(['compared' => true, 'reason' => null, 'ratio' => 0.0, 'pixels' => 0, 'diff' => null], $result);
  }

  public function ignoresTheNoiseOfJpegCompression(UnitTester $I): void
  {
    $result = (new ScreenshotDiff())->compare(self::shot(quality: 55), self::shot(quality: 70));

    $I->assertTrue($result['compared']);
    // Some edges of text and color blocks only: well below the default threshold.
    $I->assertLessThan(\App\Entity\WebJourney::DEFAULT_VISUAL_THRESHOLD / 2, $result['ratio']);
  }

  public function measuresAndHighlightsAChange(UnitTester $I): void
  {
    // A 100 x 50 block moved: 2 x 5,000 pixels of 320 x 200 change, about 15.6 %.
    $result = (new ScreenshotDiff())->compare(self::shot(), self::shot(blockX: 200));

    $I->assertTrue($result['compared']);
    $I->assertEqualsWithDelta(15.6, $result['ratio'], 1.0);
    $I->assertStringStartsWith("\xFF\xD8", (string) $result['diff']);
    $highlight = imagecreatefromstring((string) $result['diff']);
    // Red where the block was, faded gray elsewhere.
    $changed = imagecolorat($highlight, 60, 60);
    $I->assertGreaterThan(180, ($changed >> 16) & 0xFF);
    $I->assertLessThan(80, ($changed >> 8) & 0xFF);
    $unchanged = imagecolorat($highlight, 10, 190);
    $I->assertEqualsWithDelta(($unchanged >> 16) & 0xFF, ($unchanged >> 8) & 0xFF, 8);
  }

  public function anotherSizeIsAWholeChange(UnitTester $I): void
  {
    $result = (new ScreenshotDiff())->compare(self::shot(), self::shot(width: 300));

    $I->assertSame([false, 'size', 100.0, null], [$result['compared'], $result['reason'], $result['ratio'], $result['diff']]);
  }

  public function refusesWhatIsNotAnImage(UnitTester $I): void
  {
    $I->assertSame('unreadable', (new ScreenshotDiff())->compare('not an image', self::shot())['reason']);
  }

  private static function shot(int $width = 320, int $blockX = 50, int $quality = 90): string
  {
    $image = imagecreatetruecolor($width, 200);
    imagefill($image, 0, 0, imagecolorallocate($image, 245, 245, 245));
    imagefilledrectangle($image, $blockX, 40, $blockX + 99, 89, imagecolorallocate($image, 20, 60, 200));
    imagestring($image, 3, 10, 150, 'Capture State', imagecolorallocate($image, 30, 30, 30));
    ob_start();
    imagejpeg($image, null, $quality);

    return (string) ob_get_clean();
  }
}
