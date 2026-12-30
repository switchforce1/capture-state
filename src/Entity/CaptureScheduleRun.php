<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CaptureScheduleRunRepository;
use Doctrine\ORM\Mapping as ORM;

/** One run of a capture schedule, from the queue to its outcome. */
#[ORM\Entity(repositoryClass: CaptureScheduleRunRepository::class)]
#[ORM\Index(name: 'capture_schedule_run_history', columns: ['schedule_id', 'queued_at'])]
class CaptureScheduleRun
{
  use HasUuid;
  use ReadsVisibleOnly;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 16)]
  private string $status = CaptureSchedule::STATUS_QUEUED;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $startedAt = null;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $finishedAt = null;

  #[ORM\Column(type: 'text', nullable: true)]
  private ?string $message = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?SourceGroupSnapshot $groupSnapshot = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?SourceGroupComparison $groupComparison = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Snapshot $snapshot = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Comparison $comparison = null;

  /**
   * Outcome of each verification on each capture.
   *
   * @var list<array{source: string, rule: array<string, ?string>, passed: bool, actual: ?string, reason: ?string}>
   */
  #[ORM\Column(type: 'json', nullable: true)]
  private ?array $checkResults = null;

  /** The test of a journey schedule, kept in the journey's history; null once pruned from it. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?WebJourneyRun $journeyRun = null;

  /** The run of a scenario schedule; null once pruned from the scenario's history. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?ScenarioRun $scenarioRun = null;

  /** Number of AI analyses recorded by this run. */
  #[ORM\Column(nullable: true)]
  private ?int $aiAnalyses = null;

  /** Comparisons of this run with a significant difference, see Comparison::isChanged(). */
  #[ORM\Column(nullable: true)]
  private ?int $changedComparisons = null;

  /** Breaking changes of this run's comparisons (JSON contents), see Comparison::getBreakingChanges(). */
  #[ORM\Column(nullable: true)]
  private ?int $breakingChanges = null;

  public function __construct(
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CaptureSchedule $schedule,
    #[ORM\Column]
    private bool $manual,
    #[ORM\Column]
    private \DateTimeImmutable $queuedAt,
  ) {
    $this->initializeUuid();
  }

  public function start(\DateTimeImmutable $at): void
  {
    $this->status = CaptureSchedule::STATUS_RUNNING;
    $this->startedAt = $at;
  }

  public function finish(
    string $status,
    ?string $message,
    \DateTimeImmutable $at,
    SourceGroupSnapshot|Snapshot|null $capture = null,
    SourceGroupComparison|Comparison|null $comparison = null,
  ): void
  {
    $this->status = $status;
    $this->message = $message;
    $this->finishedAt = $at;
    $this->attach($capture, $comparison);
  }

  /** The capture and comparison of the run, kept before it finishes while the AI worker analyses them. */
  public function attach(SourceGroupSnapshot|Snapshot|null $capture, SourceGroupComparison|Comparison|null $comparison): void
  {
    $this->groupSnapshot = $capture instanceof SourceGroupSnapshot ? $capture : null;
    $this->snapshot = $capture instanceof Snapshot ? $capture : null;
    $this->groupComparison = $comparison instanceof SourceGroupComparison ? $comparison : null;
    $this->comparison = $comparison instanceof Comparison ? $comparison : null;
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getSchedule(): CaptureSchedule
  {
    return $this->schedule;
  }

  public function isManual(): bool
  {
    return $this->manual;
  }

  public function getStatus(): string
  {
    return $this->status;
  }

  public function getQueuedAt(): \DateTimeImmutable
  {
    return $this->queuedAt;
  }

  public function getStartedAt(): ?\DateTimeImmutable
  {
    return $this->startedAt;
  }

  public function getFinishedAt(): ?\DateTimeImmutable
  {
    return $this->finishedAt;
  }

  /** Seconds between the start and the end, or null while it is not over. */
  public function getDuration(): ?int
  {
    return $this->startedAt === null || $this->finishedAt === null
      ? null
      : max(0, $this->finishedAt->getTimestamp() - $this->startedAt->getTimestamp());
  }

  public function getMessage(): ?string
  {
    return $this->message;
  }

  public function getGroupSnapshot(): ?SourceGroupSnapshot
  {
    return $this->groupSnapshot;
  }

  public function getSnapshot(): ?Snapshot
  {
    return self::visible($this->snapshot);
  }

  /** @return list<array{source: string, rule: array<string, ?string>, passed: bool, actual: ?string, reason: ?string}> */
  public function getCheckResults(): array
  {
    return $this->checkResults ?? [];
  }

  /** @param list<array{source: string, rule: array<string, ?string>, passed: bool, actual: ?string, reason: ?string}> $results */
  public function setCheckResults(array $results): self
  {
    $this->checkResults = $results === [] ? null : $results;

    return $this;
  }

  public function getFailedChecks(): int
  {
    return count(array_filter($this->getCheckResults(), static fn (array $result): bool => !$result['passed']));
  }

  public function getAiAnalyses(): ?int
  {
    return $this->aiAnalyses;
  }

  public function setAiAnalyses(?int $aiAnalyses): self
  {
    $this->aiAnalyses = $aiAnalyses;

    return $this;
  }

  public function getJourneyRun(): ?WebJourneyRun
  {
    return $this->journeyRun;
  }

  public function setJourneyRun(?WebJourneyRun $journeyRun): self
  {
    $this->journeyRun = $journeyRun;

    return $this;
  }

  public function getScenarioRun(): ?ScenarioRun
  {
    return $this->scenarioRun;
  }

  public function setScenarioRun(?ScenarioRun $scenarioRun): self
  {
    $this->scenarioRun = $scenarioRun;

    return $this;
  }

  public function getComparison(): ?Comparison
  {
    return self::visible($this->comparison);
  }

  public function getGroupComparison(): ?SourceGroupComparison
  {
    return $this->groupComparison;
  }

  public function getChangedComparisons(): ?int
  {
    return $this->changedComparisons;
  }

  public function setChangedComparisons(?int $count): self
  {
    $this->changedComparisons = $count;

    return $this;
  }

  public function getBreakingChanges(): ?int
  {
    return $this->breakingChanges;
  }

  public function setBreakingChanges(?int $count): self
  {
    $this->breakingChanges = $count;

    return $this;
  }

  /**
   * What a pipeline makes of the run, see the API's GET /runs/{id}: pending while it waits or runs;
   * failed when it failed, was cancelled, failed its checks or missed sources; changed when a comparison
   * kept a significant difference; passed otherwise.
   */
  public function getOutcome(): string
  {
    return match (true) {
      in_array($this->status, [CaptureSchedule::STATUS_QUEUED, CaptureSchedule::STATUS_RUNNING], true) => 'pending',
      $this->status !== CaptureSchedule::STATUS_SUCCESS => 'failed',
      ($this->changedComparisons ?? 0) > 0 => 'changed',
      default => 'passed',
    };
  }
}
