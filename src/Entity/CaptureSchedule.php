<?php

declare(strict_types=1);

namespace App\Entity;

use App\Builder\CronExpressionBuilder;
use App\Repository\CaptureScheduleRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Captures a source collection on a cron schedule, then optionally compares
 * the new capture with the previous one. The worker runs it, see
 * App\Scheduler\CaptureScheduleProvider.
 */
#[ORM\Entity(repositoryClass: CaptureScheduleRepository::class)]
#[ORM\HasLifecycleCallbacks]
class CaptureSchedule
{
  public const STATUS_QUEUED = 'queued';
  public const STATUS_RUNNING = 'running';
  public const STATUS_SUCCESS = 'success';
  public const STATUS_PARTIAL = 'partial';
  public const STATUS_FAILED = 'failed';
  /** Switched off while its run was waiting. */
  public const STATUS_CANCELLED = 'cancelled';

  /** More runs would overload the captured APIs. They are also spread out: one every 15 minutes at most. */
  public const MAX_RUNS_PER_HOUR = 4;
  public const MIN_INTERVAL_SECONDS = 3600 / self::MAX_RUNS_PER_HOUR;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 255)]
  #[Assert\NotBlank]
  private ?string $name = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
  #[Assert\NotNull]
  private ?SourceGroup $sourceGroup = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?User $owner = null;

  #[ORM\Column(length: 64)]
  #[Assert\NotBlank]
  private string $cronExpression = '0 * * * *';

  #[ORM\Column(length: 64)]
  #[Assert\Timezone]
  private string $timezone = 'Europe/Paris';

  #[ORM\Column]
  private bool $enabled = true;

  #[ORM\Column]
  private bool $compareWithPrevious = true;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $nextRunAt = null;

  #[ORM\Column(nullable: true)]
  private ?\DateTimeImmutable $lastRunAt = null;

  #[ORM\Column(length: 16, nullable: true)]
  private ?string $lastStatus = null;

  #[ORM\Column(type: 'text', nullable: true)]
  private ?string $lastMessage = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?SourceGroupSnapshot $lastGroupSnapshot = null;

  #[ORM\Column]
  private \DateTimeImmutable $createdAt;

  #[ORM\Column]
  private \DateTimeImmutable $updatedAt;

  public function __construct()
  {
    $this->createdAt = new \DateTimeImmutable();
    $this->updatedAt = new \DateTimeImmutable();
  }

  #[ORM\PreUpdate]
  public function touch(): void
  {
    $this->updatedAt = new \DateTimeImmutable();
  }

  #[Assert\Callback]
  public function validateCronExpression(ExecutionContextInterface $context): void
  {
    if ($this->cronExpression === '') {
      return; // Reported by NotBlank.
    }
    if (!CronExpressionBuilder::isUsable($this->cronExpression)) {
      $context->buildViolation('error.schedule_invalid_cron')
        ->atPath('cronExpression')
        ->setTranslationDomain('messages')
        ->addViolation();

      return;
    }

    if (CronExpressionBuilder::shortestInterval($this->cronExpression, self::MIN_INTERVAL_SECONDS) < self::MIN_INTERVAL_SECONDS) {
      $context->buildViolation('error.schedule_too_frequent')
        ->setParameter('max', (string) self::MAX_RUNS_PER_HOUR)
        ->setParameter('minutes', (string) intdiv(self::MIN_INTERVAL_SECONDS, 60))
        ->atPath('cronExpression')
        ->setTranslationDomain('messages')
        ->addViolation();
    }
  }

  /**
   * Plans the next run strictly after $now, in the schedule's time zone.
   * A disabled schedule or an invalid expression has no next run.
   */
  public function planNextRun(\DateTimeImmutable $now = new \DateTimeImmutable()): self
  {
    if (!$this->enabled || !CronExpressionBuilder::isUsable($this->cronExpression)) {
      $this->nextRunAt = null;

      return $this;
    }

    [$next] = CronExpressionBuilder::nextRuns($this->cronExpression, $this->timeZoneObject(), 1, $now);
    // Stored in the server time zone, like the other dates of the application.
    $this->nextRunAt = $next->setTimezone(new \DateTimeZone(date_default_timezone_get()));

    return $this;
  }

  public function isDue(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
  {
    return $this->enabled && $this->nextRunAt !== null && $this->nextRunAt <= $now;
  }

  /** Status of a run that is not over: queued, running or cancelled. */
  public function markAs(string $status): self
  {
    $this->lastStatus = $status;

    return $this;
  }

  public function recordRun(string $status, ?string $message, ?SourceGroupSnapshot $groupSnapshot, \DateTimeImmutable $at = new \DateTimeImmutable()): self
  {
    $this->lastRunAt = $at;
    $this->lastStatus = $status;
    $this->lastMessage = $message;
    if ($groupSnapshot !== null) {
      $this->lastGroupSnapshot = $groupSnapshot;
    }

    return $this;
  }

  private function timeZoneObject(): \DateTimeZone
  {
    try {
      return new \DateTimeZone($this->timezone);
    } catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getName(): ?string
  {
    return $this->name;
  }

  public function setName(?string $name): self
  {
    $this->name = $name;

    return $this;
  }

  public function getSourceGroup(): ?SourceGroup
  {
    return $this->sourceGroup;
  }

  public function setSourceGroup(?SourceGroup $sourceGroup): self
  {
    $this->sourceGroup = $sourceGroup;

    return $this;
  }

  public function getOwner(): ?User
  {
    return $this->owner;
  }

  public function setOwner(?User $owner): self
  {
    $this->owner = $owner;

    return $this;
  }

  public function getCronExpression(): string
  {
    return $this->cronExpression;
  }

  public function setCronExpression(?string $cronExpression): self
  {
    $this->cronExpression = trim((string) $cronExpression);

    return $this;
  }

  public function getTimezone(): string
  {
    return $this->timezone;
  }

  public function setTimezone(?string $timezone): self
  {
    $this->timezone = (string) $timezone;

    return $this;
  }

  public function isEnabled(): bool
  {
    return $this->enabled;
  }

  public function setEnabled(bool $enabled): self
  {
    $this->enabled = $enabled;

    return $this;
  }

  public function isCompareWithPrevious(): bool
  {
    return $this->compareWithPrevious;
  }

  public function setCompareWithPrevious(bool $compareWithPrevious): self
  {
    $this->compareWithPrevious = $compareWithPrevious;

    return $this;
  }

  public function getNextRunAt(): ?\DateTimeImmutable
  {
    return $this->nextRunAt;
  }

  public function getLastRunAt(): ?\DateTimeImmutable
  {
    return $this->lastRunAt;
  }

  public function getLastStatus(): ?string
  {
    return $this->lastStatus;
  }

  public function getLastMessage(): ?string
  {
    return $this->lastMessage;
  }

  public function getLastGroupSnapshot(): ?SourceGroupSnapshot
  {
    return $this->lastGroupSnapshot;
  }

  public function getCreatedAt(): \DateTimeImmutable
  {
    return $this->createdAt;
  }

  public function getUpdatedAt(): \DateTimeImmutable
  {
    return $this->updatedAt;
  }

  public function __toString(): string
  {
    return (string) $this->name;
  }
}
