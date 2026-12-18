<?php

declare(strict_types=1);

namespace App\Scenario\Message;

/** Runs one queued run of a scenario, see App\Scenario\Handler\RunScenarioHandler. */
final readonly class RunScenario
{
  public function __construct(public int $runId)
  {
  }
}
