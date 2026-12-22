<?php

declare(strict_types=1);

namespace App\Ai\Handler;

use App\Ai\Message\AnalyzeScheduleRun;
use App\Ai\ScheduledAnalysis;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Comparison;
use App\Scheduler\ScheduleRunFinisher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Analyses the changed comparisons of a scheduled run, then finishes the run and notifies its owner. Like the
 * capture worker, it records failures on the run rather than throwing: a retry would bill the analyses again.
 */
#[AsMessageHandler]
final class AnalyzeScheduleRunHandler
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ScheduledAnalysis $analysis,
    private readonly ScheduleRunFinisher $finisher,
    private readonly TranslatorInterface $translator,
    private readonly LoggerInterface $logger,
  ) {
  }

  public function __invoke(AnalyzeScheduleRun $message): void
  {
    $run = $this->entityManager->find(CaptureScheduleRun::class, $message->runId);
    if (!$run instanceof CaptureScheduleRun || $run->getStatus() !== CaptureSchedule::STATUS_RUNNING) {
      return;
    }
    $errors = $message->errors;
    if ($run->getAiAnalyses() !== null) {
      // Delivered again: the AI worker stopped during the analyses. Asking again would bill them twice.
      $errors[] = $this->translator->trans('schedule.ai_interrupted');
      $this->finisher->complete($run, $message->captured, $errors, $message->compared, $run->getAiAnalyses());

      return;
    }
    // Marks the analyses as started, see above.
    $run->setAiAnalyses(0);
    $this->entityManager->flush();

    $analysed = 0;
    try {
      $comparisons = $this->comparisons($message->comparisonIds);
      [$analysed, $aiErrors] = $this->analysis->analyze($run->getSchedule(), $comparisons);
      array_push($errors, ...$aiErrors);
    } catch (\Throwable $exception) {
      $this->logger->error('AI analyses of schedule run {id} failed: {message}', [
        'id' => $message->runId,
        'message' => $exception->getMessage(),
        'exception' => $exception,
      ]);
      if (!$this->entityManager->isOpen()) {
        throw $exception;
      }
      $errors[] = $exception->getMessage();
    }
    $run->setAiAnalyses($analysed);
    $this->finisher->complete($run, $message->captured, $errors, $message->compared, $analysed);
  }

  /**
   * The comparisons still there, in the order of the run.
   *
   * @param list<int> $ids
   *
   * @return list<Comparison>
   */
  private function comparisons(array $ids): array
  {
    $found = [];
    foreach ($this->entityManager->getRepository(Comparison::class)->findBy(['id' => $ids]) as $comparison) {
      $found[$comparison->getId()] = $comparison;
    }

    return array_values(array_filter(array_map(static fn (int $id): ?Comparison => $found[$id] ?? null, $ids)));
  }
}
