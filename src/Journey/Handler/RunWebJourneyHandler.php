<?php

declare(strict_types=1);

namespace App\Journey\Handler;

use App\Entity\WebJourneyRun;
use App\Journey\BrowserSlots;
use App\Journey\JourneyTester;
use App\Journey\Message\RunWebJourney;
use App\Repository\WebJourneyRunRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Runs a test of a web journey started by hand, see JourneyLauncher, once its user has a free browser slot. */
#[AsMessageHandler]
final class RunWebJourneyHandler
{
  public function __construct(
    private readonly WebJourneyRunRepository $runs,
    private readonly JourneyTester $tester,
    private readonly BrowserSlots $slots,
    private readonly ClockInterface $clock,
  ) {
  }

  public function __invoke(RunWebJourney $message): void
  {
    $run = $this->runs->find($message->runId);
    if (!$run instanceof WebJourneyRun) {
      return;
    }
    if ($run->getStatus() !== WebJourneyRun::STATUS_QUEUED) {
      // Delivered again: the worker stopped during this test. Running it again would act on the site twice.
      if ($run->getStatus() === WebJourneyRun::STATUS_RUNNING) {
        $this->tester->finish($run, WebJourneyRun::STATUS_ERROR, 'journey.error.interrupted');
      }

      return;
    }
    if (!$this->slots->claim($run->getStartedBy(), fn () => $run->start($this->clock->now()))) {
      $this->slots->postpone($message);

      return;
    }
    $this->tester->test($run);
  }
}
