<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\AiComparison;
use App\Ai\ConnectorVault;
use App\Ai\Handler\AnalyzeScheduleRunHandler;
use App\Ai\Message\AnalyzeScheduleRun;
use App\Ai\ScheduleConnectorResolver;
use App\Ai\ScheduledAnalysis;
use App\Builder\ComparisonBuilder;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Notification\ScheduleRunNotifier;
use App\Repository\AiComparisonAnalysisRepository;
use App\Repository\AiConnectorRepository;
use App\Scheduler\ScheduleRunFinisher;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\UnitTester;

/** The AI worker's part of a scheduled run: the analyses, then the end of the run with what the capture worker counted. */
final class AnalyzeScheduleRunHandlerCest
{
  public function finishesTheRunWithTheAnalyses(UnitTester $I): void
  {
    [$run, $snapshot] = $this->running();

    $this->handle($run, $this->analysis());

    // The schedule has no connector left: the analysis fails, the run keeps its capture and ends partial.
    $I->assertSame(CaptureSchedule::STATUS_PARTIAL, $run->getStatus());
    $I->assertNotNull($run->getFinishedAt());
    $I->assertSame($snapshot, $run->getSnapshot());
    $I->assertSame(0, $run->getAiAnalyses());
    $I->assertSame(CaptureSchedule::STATUS_PARTIAL, $run->getSchedule()->getLastStatus());
    $lines = explode("\n", (string) $run->getMessage());
    $I->assertStringContainsString('schedule.summary_analyses', $lines[0]);
    $I->assertSame(['Staging : timeout', 'error.schedule_ai_connector_unavailable'], array_slice($lines, 1));
  }

  public function doesNotAnalyseAgainAfterAnInterruption(UnitTester $I): void
  {
    [$run] = $this->running();
    // The first delivery marked the analyses as started.
    $run->setAiAnalyses(0);

    // Analysing again would fail: this one has no dependency.
    $this->handle($run, new \ReflectionClass(ScheduledAnalysis::class)->newInstanceWithoutConstructor());

    $I->assertSame(CaptureSchedule::STATUS_PARTIAL, $run->getStatus());
    $I->assertStringEndsWith("\nStaging : timeout\nschedule.ai_interrupted", (string) $run->getMessage());
  }

  public function leavesAFinishedRunAlone(UnitTester $I): void
  {
    [$run] = $this->running();
    $run->finish(CaptureSchedule::STATUS_FAILED, 'schedule.interrupted', new \DateTimeImmutable());

    $this->handle($run, new \ReflectionClass(ScheduledAnalysis::class)->newInstanceWithoutConstructor());

    $I->assertSame('schedule.interrupted', $run->getMessage());
    $I->assertNull($run->getAiAnalyses());
  }

  /** @return array{CaptureScheduleRun, Snapshot} */
  private function running(): array
  {
    $source = new Source()->setLabel('Production');
    $schedule = new CaptureSchedule()->setName('Nightly')->setTargetType(CaptureSchedule::TARGET_SOURCE)->setSource($source)->setAiAnalysis(true);
    $run = new CaptureScheduleRun($schedule, false, new \DateTimeImmutable());
    $run->start(new \DateTimeImmutable());
    $snapshot = new Snapshot()->setSource($source);
    $run->attach($snapshot, null);

    return [$run, $snapshot];
  }

  private function analysis(): ScheduledAnalysis
  {
    $unused = static fn (string $class): object => new \ReflectionClass($class)->newInstanceWithoutConstructor();

    return new ScheduledAnalysis(
      $unused(AiComparison::class),
      new ScheduleConnectorResolver($unused(AiConnectorRepository::class), $unused(ConnectorVault::class)),
      new ComparisonBuilder(),
      $unused(AiComparisonAnalysisRepository::class),
      new IdentityTranslator(),
    );
  }

  private function handle(CaptureScheduleRun $run, ScheduledAnalysis $analysis): void
  {
    $translator = new IdentityTranslator();
    $entityManager = Stub::makeEmpty(EntityManagerInterface::class, [
      'find' => $run,
      'getRepository' => Stub::makeEmpty(EntityRepository::class, ['findBy' => []]),
      'isOpen' => true,
    ]);
    $finisher = new ScheduleRunFinisher($entityManager, new MockClock(), $translator, new \ReflectionClass(ScheduleRunNotifier::class)->newInstanceWithoutConstructor());
    $handler = new AnalyzeScheduleRunHandler($entityManager, $analysis, $finisher, $translator, new NullLogger());

    $handler(new AnalyzeScheduleRun(1, [3], 2, null, ['Staging : timeout']));
  }
}
