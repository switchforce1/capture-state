<?php

declare(strict_types=1);

namespace App\Retention;

/** What CaptureRetention::purge() deleted, or would delete in a dry run (captures only then). */
final readonly class PurgeResult
{
  public function __construct(
    public int $captures,
    public int $collectionCaptures,
    public bool $dryRun,
  ) {
  }
}
