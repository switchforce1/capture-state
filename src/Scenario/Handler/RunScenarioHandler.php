<?php

declare(strict_types=1);

namespace App\Scenario\Handler;

use App\Entity\ScenarioRun;
use App\Repository\ScenarioRunRepository;
use App\Scenario\Message\RunScenario;
use App\Scenario\ScenarioExecutor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Runs a scenario started by hand, see ScenarioLauncher. */
#[AsMessageHandler]
final class RunScenarioHandler
{
  public function __construct(
    private readonly ScenarioRunRepository $runs,
    private readonly ScenarioExecutor $executor,
  ) {
  }

  public function __invoke(RunScenario $message): void
  {
    $run = $this->runs->find($message->runId);
    if (!$run instanceof ScenarioRun) {
      return;
    }
    if ($run->getStatus() !== ScenarioRun::STATUS_QUEUED) {
      // Delivered again: the worker stopped during this run. Running it again would act on the sites twice.
      if ($run->getStatus() === ScenarioRun::STATUS_RUNNING) {
        $this->executor->finish($run, ScenarioRun::STATUS_ERROR, 'scenario.error.interrupted');
      }

      return;
    }
    $this->executor->execute($run);
  }
}
