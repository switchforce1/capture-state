<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Screenshots of the steps of a journey run, as JPEG (table web_journey_screenshot,
 * outside the mapping, deleted with their run). Reach them through a run of a
 * journey loaded with the capture_access filter.
 */
final class WebJourneyScreenshotRepository
{
  /** Larger images are not kept. */
  public const MAX_BYTES = 1024 * 1024;

  public function __construct(private readonly Connection $db)
  {
  }

  /** Whether the image was kept. */
  public function save(int $runId, int $step, string $jpeg): bool
  {
    if ($jpeg === '' || strlen($jpeg) > self::MAX_BYTES || !str_starts_with($jpeg, "\xFF\xD8")) {
      return false;
    }
    $this->db->executeStatement(
      'INSERT INTO web_journey_screenshot (run_id, step, image) VALUES (?, ?, ?) ON CONFLICT (run_id, step) DO UPDATE SET image = EXCLUDED.image',
      [$runId, $step, $jpeg],
      [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::LARGE_OBJECT],
    );

    return true;
  }

  public function find(int $runId, int $step): ?string
  {
    $image = $this->db->fetchOne('SELECT image FROM web_journey_screenshot WHERE run_id = ? AND step = ?', [$runId, $step]);
    if (is_resource($image)) {
      $image = stream_get_contents($image);
    }

    return is_string($image) ? $image : null;
  }

  /** The highlight of the pixels that changed since the compared test, a JPEG from ScreenshotDiff. */
  public function saveDiff(int $runId, int $step, string $jpeg): bool
  {
    if ($jpeg === '' || strlen($jpeg) > self::MAX_BYTES || !str_starts_with($jpeg, "\xFF\xD8")) {
      return false;
    }

    return $this->db->executeStatement(
      'UPDATE web_journey_screenshot SET diff = ? WHERE run_id = ? AND step = ?',
      [$jpeg, $runId, $step],
      [ParameterType::LARGE_OBJECT, ParameterType::INTEGER, ParameterType::INTEGER],
    ) > 0;
  }

  public function findDiff(int $runId, int $step): ?string
  {
    $image = $this->db->fetchOne('SELECT diff FROM web_journey_screenshot WHERE run_id = ? AND step = ?', [$runId, $step]);
    if (is_resource($image)) {
      $image = stream_get_contents($image);
    }

    return is_string($image) ? $image : null;
  }
}
