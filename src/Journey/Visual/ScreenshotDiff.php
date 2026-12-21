<?php

declare(strict_types=1);

namespace App\Journey\Visual;

/**
 * Compares two screenshots pixel by pixel, the way pixelmatch does: two pixels differ
 * when their perceived color distance (YIQ) exceeds PIXEL_THRESHOLD, which ignores the
 * noise of JPEG compression. Returns the share of differing pixels and a highlight
 * image: the new screenshot faded to gray, the differing pixels in red.
 *
 * The images come from the journey's browser, whose viewport is fixed: larger ones are
 * refused before being decoded.
 */
final class ScreenshotDiff
{
  /** Per-pixel sensitivity, from 0 (any change) to 1; pixelmatch's default. */
  public const float PIXEL_THRESHOLD = 0.1;
  public const int MAX_PIXELS = 1920 * 1200;
  /** Largest YIQ distance between two colors. */
  private const float MAX_DELTA = 35215.0;

  /**
   * @return array{compared: bool, reason: ?string, ratio: float, pixels: int, diff: ?string}
   *         ratio in percent of the pixels; diff a JPEG, null when not compared or identical
   */
  public function compare(string $before, string $after): array
  {
    $sizeBefore = @getimagesizefromstring($before);
    $sizeAfter = @getimagesizefromstring($after);
    if ($sizeBefore === false || $sizeAfter === false || $sizeBefore[0] * $sizeBefore[1] > self::MAX_PIXELS || $sizeAfter[0] * $sizeAfter[1] > self::MAX_PIXELS) {
      return ['compared' => false, 'reason' => 'unreadable', 'ratio' => 0.0, 'pixels' => 0, 'diff' => null];
    }
    [$width, $height] = $sizeAfter;
    if ($sizeBefore[0] !== $width || $sizeBefore[1] !== $height) {
      return ['compared' => false, 'reason' => 'size', 'ratio' => 100.0, 'pixels' => $width * $height, 'diff' => null];
    }
    if ($before === $after) {
      return ['compared' => true, 'reason' => null, 'ratio' => 0.0, 'pixels' => 0, 'diff' => null];
    }
    $a = @imagecreatefromstring($before);
    $b = @imagecreatefromstring($after);
    if ($a === false || $b === false) {
      return ['compared' => false, 'reason' => 'unreadable', 'ratio' => 0.0, 'pixels' => 0, 'diff' => null];
    }

    $limit = self::MAX_DELTA * self::PIXEL_THRESHOLD * self::PIXEL_THRESHOLD;
    $differing = [];
    for ($y = 0; $y < $height; ++$y) {
      for ($x = 0; $x < $width; ++$x) {
        $first = imagecolorat($a, $x, $y);
        $second = imagecolorat($b, $x, $y);
        if ($first === $second) {
          continue;
        }
        $r1 = ($first >> 16) & 0xFF;
        $g1 = ($first >> 8) & 0xFF;
        $b1 = $first & 0xFF;
        $r2 = ($second >> 16) & 0xFF;
        $g2 = ($second >> 8) & 0xFF;
        $b2 = $second & 0xFF;
        $luma = ($r1 - $r2) * 0.29889531 + ($g1 - $g2) * 0.58662247 + ($b1 - $b2) * 0.11448223;
        $i = ($r1 - $r2) * 0.59597799 - ($g1 - $g2) * 0.2741761 - ($b1 - $b2) * 0.32180189;
        $q = ($r1 - $r2) * 0.21147017 - ($g1 - $g2) * 0.52261711 + ($b1 - $b2) * 0.31114694;
        if (0.5053 * $luma * $luma + 0.299 * $i * $i + 0.1957 * $q * $q > $limit) {
          $differing[] = $y * $width + $x;
        }
      }
    }

    $count = count($differing);
    $diff = null;
    if ($count > 0) {
      // The new screenshot, faded, so that the red stands out where it changed.
      imagefilter($b, IMG_FILTER_GRAYSCALE);
      imagefilter($b, IMG_FILTER_BRIGHTNESS, 120);
      $red = imagecolorallocate($b, 230, 0, 30);
      foreach ($differing as $position) {
        imagesetpixel($b, $position % $width, intdiv($position, $width), $red);
      }
      ob_start();
      imagejpeg($b, null, 80);
      $diff = (string) ob_get_clean();
    }

    return ['compared' => true, 'reason' => null, 'ratio' => round($count * 100 / ($width * $height), 3), 'pixels' => $count, 'diff' => $diff];
  }
}
