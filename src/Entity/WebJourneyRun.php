<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WebJourneyRunRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One test of a web journey, from the queue to its outcome. The steps are
 * recorded while the journey runs, so that its page shows them live; their
 * screenshots are in the table web_journey_screenshot (WebJourneyScreenshotRepository).
 * Outside the capture_access filter: reach a run through its journey.
 */
#[ORM\Entity(repositoryClass: WebJourneyRunRepository::class)]
#[ORM\Index(name: 'web_journey_run_history', columns: ['journey_id', 'queued_at'])]
class WebJourneyRun
{
  use HasUuid;

  public const STATUS_QUEUED = 'queued';
  public const STATUS_RUNNING = 'running';
  public const STATUS_PASSED = 'passed';
  public const STATUS_FAILED = 'failed';
  public const STATUS_ERROR = 'error';
  /** Stopped by a user while it waited or ran, see WebJourneyRunRepository::requestStop(). */
  public const STATUS_STOPPED = 'stopped';

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 16)]
  private string $status = self::STATUS_QUEUED;

  /** The mode of the journey when the run started: it may change since. */
  #[ORM\Column(length: 16)]
  private string $mode;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $startedAt = null;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $finishedAt = null;

  /**
   * When a user asked to stop the run; the worker checks it while the journey runs. Written by
   * WebJourneyRunRepository::requestStop(), outside the unit of work of the worker running it.
   */
  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $stopRequestedAt = null;

  /** Why the run failed or could not run: a translation key or the error of the journey. */
  #[ORM\Column(type: 'text', nullable: true)]
  private ?string $error = null;

  /**
   * The steps, in order.
   *
   * @var list<array{index: int, action: string, target: ?string, value: ?string, note: ?string, passed: bool, error: ?string, url: ?string, title: ?string, screenshot: bool}>
   */
  #[ORM\Column(type: 'json')]
  private array $steps = [];

  /**
   * The comparison of its screenshots with those of an earlier test, see App\Journey\Visual\VisualCheck;
   * null when the journey does not compare them, or nothing could be compared.
   *
   * @var array{baseline: int, baseline_at: string, threshold: float, mode: string, max: float, failed: bool, steps: list<array{index: int, compared: bool, reason: ?string, ratio: float, diff: bool}>}|null
   */
  #[ORM\Column(type: 'json', nullable: true)]
  private ?array $visual = null;

  /** The schedule that started the run; null for a test started by hand, or once the schedule is deleted. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?CaptureSchedule $schedule = null;

  /** The scenario run this test is a step of; null otherwise, or once that run is pruned. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?ScenarioRun $scenarioRun = null;

  public function __construct(
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WebJourney $journey,
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $startedBy,
    #[ORM\Column]
    private \DateTimeImmutable $queuedAt,
    /** Language of the AI's notes, the interface language of whoever started the run. */
    #[ORM\Column(length: 5)]
    private string $locale = 'fr',
  ) {
    $this->initializeUuid();
    $this->mode = $journey->getMode();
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

  /** @param array{index: int, action: string, target: ?string, value: ?string, note: ?string, passed: bool, error: ?string, url: ?string, title: ?string, screenshot: bool} $step */
  public function addStep(array $step): void
  {
    $this->steps[] = $step;
  }

  /** @return array{baseline: int, baseline_at: string, threshold: float, mode: string, max: float, failed: bool, steps: list<array{index: int, compared: bool, reason: ?string, ratio: float, diff: bool}>}|null */
  public function getVisual(): ?array
  {
    return $this->visual;
  }

  /** @param array{baseline: int, baseline_at: string, threshold: float, mode: string, max: float, failed: bool, steps: list<array{index: int, compared: bool, reason: ?string, ratio: float, diff: bool}>}|null $visual */
  public function setVisual(?array $visual): void
  {
    $this->visual = $visual;
  }

  /** The visual comparison of one step, by its index. */
  public function getVisualStep(int $index): ?array
  {
    foreach ($this->visual['steps'] ?? [] as $step) {
      if ($step['index'] === $index) {
        return $step;
      }
    }

    return null;
  }

  /** Whether it has a screenshot, so that later tests may be compared with it. */
  public function hasScreenshots(): bool
  {
    foreach ($this->steps as $step) {
      if ($step['screenshot'] ?? false) {
        return true;
      }
    }

    return false;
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

  public function getScenarioRun(): ?ScenarioRun
  {
    return $this->scenarioRun;
  }

  public function setScenarioRun(?ScenarioRun $scenarioRun): self
  {
    $this->scenarioRun = $scenarioRun;

    return $this;
  }

  public function isActive(): bool
  {
    return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
  }

  public function getStopRequestedAt(): ?\DateTimeImmutable
  {
    return $this->stopRequestedAt;
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getJourney(): WebJourney
  {
    return $this->journey;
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

  public function getMode(): string
  {
    return $this->mode;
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
      : $this->finishedAt->getTimestamp() - $this->startedAt->getTimestamp();
  }

  public function getError(): ?string
  {
    return $this->error;
  }

  /**
   * @return list<array{index: int, action: string, target: ?string, value: ?string, note: ?string, passed: bool, error: ?string, url: ?string,
   *   title: ?string, screenshot: bool, selector?: ?string, input?: ?string, healed?: ?string}>
   */
  public function getSteps(): array
  {
    return $this->steps;
  }

  /** The steps the AI repaired, see WebJourney::isSelfHeal(). */
  public function getHealedCount(): int
  {
    return count(array_filter($this->steps, static fn (array $step): bool => ($step['healed'] ?? null) !== null));
  }
}
