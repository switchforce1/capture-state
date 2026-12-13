<?php

declare(strict_types=1);

namespace App\Scheduler;

enum LaunchOutcome
{
  case Queued;
  /** The previous run is still waiting or in progress. */
  case AlreadyActive;
  /** The schedule already ran CaptureSchedule::MAX_RUNS_PER_HOUR times. */
  case LimitReached;
}
