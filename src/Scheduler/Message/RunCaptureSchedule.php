<?php

declare(strict_types=1);

namespace App\Scheduler\Message;

/** Captures the collection of one schedule, then compares it when the schedule asks for it. */
final class RunCaptureSchedule
{
  public function __construct(
    public readonly int $scheduleId,
    public readonly bool $manual = false,
    public readonly ?int $runId = null,
  ) {
  }
}
