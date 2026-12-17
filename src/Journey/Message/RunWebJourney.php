<?php

declare(strict_types=1);

namespace App\Journey\Message;

/** Runs one queued test of a web journey, see App\Journey\Handler\RunWebJourneyHandler. */
final class RunWebJourney
{
  public function __construct(public readonly int $runId)
  {
  }
}
