<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ScenarioRunRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One run of a scenario, from the queue to its outcome. Each step's result is
 * recorded as it ends, so that the scenario's page shows the run live; a
 * journey's test stays in that journey's history, a capture in the captures.
 * Outside the capture_access filter: reach a run through its scenario.
 */
#[ORM\Entity(repositoryClass: ScenarioRunRepository::class)]
#[ORM\Index(name: 'scenario_run_history', columns: ['scenario_id', 'queued_at'])]
class ScenarioRun
{
  use HasUuid;

  public const STATUS_QUEUED = 'queued';
  public const STATUS_RUNNING = 'running';
  public const STATUS_PASSED = 'passed';
  public const STATUS_FAILED = 'failed';
  public const STATUS_ERROR = 'error';

  /** Status of a step the scenario did not run, after a failure that stops it. */
  public const STEP_SKIPPED = 'skipped';

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 16)]
  private string $status = self::STATUS_QUEUED;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $startedAt = null;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $finishedAt = null;

  /** Why the run could not go on: a translation key or a message. */
  #[ORM\Column(type: 'text', nullable: true)]
  private ?string $error = null;

  /** The settings of the scenario when the run started: they may change since. */
  #[ORM\Column]
  private bool $sharedSession;

  #[ORM\Column(length: 16)]
  private string $onFailure;

  /**
   * The result of each step, in order.
   *
   * @var list<array{position: int, kind: string, label: ?string, status: string, message: ?string, journey_id: ?int, journey_run_id: ?int, snapshot_id: ?int, status_code: ?int, duration: ?int}>
   */
  #[ORM\Column(type: 'json')]
  private array $steps = [];

  /** The schedule that started the run; null for a run started by hand, or once the schedule is deleted. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?CaptureSchedule $schedule = null;

  public function __construct(
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Scenario $scenario,
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $startedBy,
    #[ORM\Column]
    private \DateTimeImmutable $queuedAt,
    /** Language of the AI's notes in the journeys, the interface language of whoever started the run. */
    #[ORM\Column(length: 5)]
    private string $locale = 'fr',
  ) {
    $this->initializeUuid();
    $this->sharedSession = $scenario->isSharedSession();
    $this->onFailure = $scenario->getOnFailure();
  }

  public function start(\DateTimeImmutable $at): void
  {
    $this->status = self::STATUS_RUNNING;
    $this->startedAt = $at;
  }

  public function finish(string $status, ?string $error, \DateTimeImmutable $at): void
  {
    $this->status = $status;
    $this->error = $error;
    $this->finishedAt = $at;
  }

  /** @param array{position: int, kind: string, label: ?string, status: string, message: ?string, journey_id: ?int, journey_run_id: ?int, snapshot_id: ?int, status_code: ?int, duration: ?int} $step */
  public function addStep(array $step): void
  {
    $this->steps[] = $step;
  }

  public function isActive(): bool
  {
    return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
  }

  /** @return array{passed: int, total: int} the steps that passed, out of those of the scenario */
  public function getTally(): array
  {
    return [
      'passed' => count(array_filter($this->steps, static fn (array $step): bool => $step['status'] === self::STATUS_PASSED)),
      'total' => count($this->steps),
    ];
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getScenario(): Scenario
  {
    return $this->scenario;
  }

  public function getStartedBy(): ?User
  {
    return $this->startedBy;
  }

  public function getQueuedAt(): \DateTimeImmutable
  {
    return $this->queuedAt;
  }

  public function getLocale(): string
  {
    return $this->locale;
  }

  public function getStatus(): string
  {
    return $this->status;
  }

  public function getStartedAt(): ?\DateTimeImmutable
  {
    return $this->startedAt;
  }

  public function getFinishedAt(): ?\DateTimeImmutable
  {
    return $this->finishedAt;
  }

  /** In seconds, once over. */
  public function getDuration(): ?int
  {
    return $this->startedAt === null || $this->finishedAt === null
      ? null
      : max(0, $this->finishedAt->getTimestamp() - $this->startedAt->getTimestamp());
  }

  public function getError(): ?string
  {
    return $this->error;
  }

  public function isSharedSession(): bool
  {
    return $this->sharedSession;
  }

  public function getOnFailure(): string
  {
    return $this->onFailure;
  }

  /** @return list<array{position: int, kind: string, label: ?string, status: string, message: ?string, journey_id: ?int, journey_run_id: ?int, snapshot_id: ?int, status_code: ?int, duration: ?int}> */
  public function getSteps(): array
  {
    return $this->steps;
  }

  public function getSchedule(): ?CaptureSchedule
  {
    return $this->schedule;
  }

  public function setSchedule(?CaptureSchedule $schedule): self
  {
    $this->schedule = $schedule;

    return $this;
  }
}
