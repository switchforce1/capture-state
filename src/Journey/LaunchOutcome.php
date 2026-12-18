<?php

declare(strict_types=1);

namespace App\Journey;

enum LaunchOutcome
{
  case Queued;
  /** A test of the journey is still waiting or in progress. */
  case AlreadyActive;
  /** The user started too many tests lately. */
  case LimitReached;
}
