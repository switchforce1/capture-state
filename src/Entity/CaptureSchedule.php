<?php

declare(strict_types=1);

namespace App\Entity;

use App\Builder\CronExpressionBuilder;
use App\Repository\CaptureScheduleRepository;
use App\Check\CheckRule;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Captures a source collection, or a single source, on a cron schedule, then
 * optionally compares the new capture with the previous one, with a chosen
 * reference (a capture collection or a source capture, like the target) or, for
 * a source, with another source captured by the same run. It can also run a web
 * journey (TARGET_JOURNEY) or a scenario (TARGET_SCENARIO): no comparison,
 * verification or analysis then, the journeys check the pages themselves. The worker runs it, see
 * App\Scheduler\CaptureScheduleProvider.
 */
#[ORM\Entity(repositoryClass: CaptureScheduleRepository::class)]
#[ORM\HasLifecycleCallbacks]
class CaptureSchedule
{
  public const TARGET_COLLECTION = 'collection';
  public const TARGET_SOURCE = 'source';
  /** A test of a web journey, recorded in the journey's history. */
  public const TARGET_JOURNEY = 'journey';
  /** A run of a scenario, recorded in the scenario's history. */
  public const TARGET_SCENARIO = 'scenario';
  public const TARGETS = [self::TARGET_COLLECTION, self::TARGET_SOURCE, self::TARGET_JOURNEY, self::TARGET_SCENARIO];

  public const COMPARE_NONE = 'none';
  public const COMPARE_PREVIOUS = 'previous';
  public const COMPARE_REFERENCE = 'reference';
  /** With another source, captured by the same run. Only for a source. */
  public const COMPARE_SOURCE = 'source';
  /** The same collection or source in another environment, captured by the same run. */
  public const COMPARE_ENVIRONMENT = 'environment';

  public const AI_DIFF = 'diff';
  public const AI_CAPTURES = 'captures';

  /** When the owner gets a notification of a run, see App\Notification\ScheduleRunNotifier. */
  public const NOTIFY_ALWAYS = 'always';
  public const NOTIFY_PROBLEMS = 'problems';
  /** A problem, or a significant difference found by a comparison (see Comparison::isChanged()). */
  public const NOTIFY_CHANGES = 'changes';
  public const NOTIFY_NEVER = 'never';

  public const STATUS_QUEUED = 'queued';
  public const STATUS_RUNNING = 'running';
  public const STATUS_SUCCESS = 'success';
  public const STATUS_PARTIAL = 'partial';
  public const STATUS_FAILED = 'failed';
  /** Captured, but at least one verification failed. */
  public const STATUS_CHECKS_FAILED = 'checks_failed';
  /** Switched off while its run was waiting. */
  public const STATUS_CANCELLED = 'cancelled';

  /** More runs would overload the captured APIs. They are also spread out: one every 15 minutes at most. */
  public const MAX_RUNS_PER_HOUR = 4;
  public const MIN_INTERVAL_SECONDS = 3600 / self::MAX_RUNS_PER_HOUR;

  use HasUuid;
  use ReadsVisibleOnly;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 255)]
  #[Assert\NotBlank]
  private ?string $name = null;

  #[ORM\Column(length: 16)]
  #[Assert\Choice(choices: self::TARGETS)]
  private string $targetType = self::TARGET_COLLECTION;

  /** The captured collection; null when the target is a source. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?SourceGroup $sourceGroup = null;

  /** The captured source; null when the target is a collection or a journey. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?Source $source = null;

  /** The journey tested by each run; null unless the target is a journey. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?WebJourney $webJourney = null;

  /** The scenario run by each run; null unless the target is a scenario. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?Scenario $scenario = null;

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

  #[ORM\Column(length: 16)]
  #[Assert\Choice(choices: [self::COMPARE_NONE, self::COMPARE_PREVIOUS, self::COMPARE_REFERENCE, self::COMPARE_SOURCE, self::COMPARE_ENVIRONMENT])]
  private string $comparisonMode = self::COMPARE_PREVIOUS;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?SourceGroupSnapshot $referenceGroupSnapshot = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Snapshot $referenceSnapshot = null;

  /** The other source of COMPARE_SOURCE; null once deleted. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Source $comparedSource = null;

  /** The environment captured, one of the target's collection; null for its default one. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Environment $environment = null;

  /** The other environment of COMPARE_ENVIRONMENT; null once deleted. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Environment $comparedEnvironment = null;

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

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Snapshot $lastSnapshot = null;

  /** An AI analysis of each new comparison, recorded in the comparison's history. */
  #[ORM\Column]
  private bool $aiAnalysis = false;

  #[ORM\Column(length: 16)]
  #[Assert\Choice(choices: [self::AI_DIFF, self::AI_CAPTURES])]
  private string $aiMode = self::AI_DIFF;

  /** A connector of the owner, used by the analysis and the AI verifications without their own connector (table ai_connector). */
  #[ORM\Column(nullable: true)]
  private ?int $aiConnectorId = null;

  /**
   * The tokens its AI calls (analyses, AI rules, journey steps) may use per calendar month; none when null.
   * Beyond, they are refused until the next month, see App\Ai\AiUsage.
   */
  #[ORM\Column(nullable: true)]
  #[Assert\Range(min: 1000, max: 1000000000)]
  private ?int $aiTokenLimit = null;

  /** Language of the AI answers, the interface language of whoever saved the schedule. */
  #[ORM\Column(length: 5)]
  private string $aiLocale = 'fr';

  /** Notifications of the runs for the owner: every run, only those with a problem, or none. */
  #[ORM\Column(length: 16, options: ['default' => self::NOTIFY_ALWAYS])]
  #[Assert\Choice(choices: [self::NOTIFY_ALWAYS, self::NOTIFY_PROBLEMS, self::NOTIFY_CHANGES, self::NOTIFY_NEVER])]
  private string $notify = self::NOTIFY_ALWAYS;

  /**
   * The owner's notification channels the reports also go to, as notify asks, see
   * App\Repository\NotificationChannelRepository: ids only, the table is outside the mapping.
   *
   * @var list<int>|null
   */
  #[ORM\Column(type: 'json', nullable: true)]
  private ?array $channelIds = null;

  /**
   * Verifications run on each capture, see App\Check\CheckRule.
   *
   * @var list<array{kind: string, target: ?string, path: ?string, operator: ?string, value: ?string, connector: ?int}>
   */
  #[ORM\Column(type: 'json')]
  private array $checks = [];

  #[ORM\Column]
  private \DateTimeImmutable $createdAt;

  #[ORM\Column]
  private \DateTimeImmutable $updatedAt;

  public function __construct()
  {
    $this->initializeUuid();
    $this->createdAt = new \DateTimeImmutable();
    $this->updatedAt = new \DateTimeImmutable();
  }

  #[ORM\PreUpdate]
  public function touch(): void
  {
    $this->updatedAt = new \DateTimeImmutable();
  }

  /** Drops what the target and the comparison do not use. Call it once the form is valid. */
  public function normalize(): self
  {
    if ($this->isTestTarget()) {
      // A journey or a scenario checks the pages itself: nothing to compare, verify or analyse.
      $this->sourceGroup = null;
      $this->source = null;
      $this->comparisonMode = self::COMPARE_NONE;
      $this->checks = [];
      $this->aiAnalysis = false;
    }
    if (!$this->isJourneyTarget()) {
      $this->webJourney = null;
    }
    if (!$this->isScenarioTarget()) {
      $this->scenario = null;
    }
    if ($this->isSourceTarget()) {
      $this->sourceGroup = null;
      $this->referenceGroupSnapshot = null;
    } elseif ($this->isCollectionTarget()) {
      $this->source = null;
      $this->referenceSnapshot = null;
    }
    if ($this->comparisonMode !== self::COMPARE_REFERENCE) {
      $this->referenceGroupSnapshot = null;
      $this->referenceSnapshot = null;
    }
    if (!$this->comparesSources()) {
      $this->comparedSource = null;
    }
    if ($this->isTestTarget()) {
      $this->environment = null;
    }
    if (!$this->comparesEnvironments()) {
      $this->comparedEnvironment = null;
    }
    if ($this->comparisonMode === self::COMPARE_NONE) {
      $this->aiAnalysis = false;
    }
    if (!$this->needsScheduleConnector()) {
      $this->aiConnectorId = null;
    }

    return $this;
  }

  public function isSourceTarget(): bool
  {
    return $this->targetType === self::TARGET_SOURCE;
  }

  public function isCollectionTarget(): bool
  {
    return $this->targetType === self::TARGET_COLLECTION;
  }

  public function isJourneyTarget(): bool
  {
    return $this->targetType === self::TARGET_JOURNEY;
  }

  public function isScenarioTarget(): bool
  {
    return $this->targetType === self::TARGET_SCENARIO;
  }

  /** A journey or a scenario: tested in a browser rather than captured, so neither compared, verified nor analysed. */
  public function isTestTarget(): bool
  {
    return $this->isJourneyTarget() || $this->isScenarioTarget();
  }

  /** Whether each run captures two different sources and compares them. */
  public function comparesSources(): bool
  {
    return $this->isSourceTarget() && $this->comparisonMode === self::COMPARE_SOURCE;
  }

  /** Whether each run captures its target in two environments and compares them. */
  public function comparesEnvironments(): bool
  {
    return ($this->isSourceTarget() || $this->isCollectionTarget()) && $this->comparisonMode === self::COMPARE_ENVIRONMENT;
  }

  /** The collection whose environments the target uses. */
  public function getTargetGroup(): ?SourceGroup
  {
    return match ($this->targetType) {
      self::TARGET_SOURCE => $this->source?->getSourceGroup(),
      self::TARGET_COLLECTION => $this->sourceGroup,
      default => null,
    };
  }

  /** The capture to compare with, when the user chose one and it still exists. */
  public function getReference(): SourceGroupSnapshot|Snapshot|null
  {
    return match ($this->targetType) {
      self::TARGET_SOURCE => $this->getReferenceSnapshot(),
      self::TARGET_COLLECTION => $this->referenceGroupSnapshot,
      default => null,
    };
  }

  public function hasAiChecks(): bool
  {
    foreach ($this->checks as $rule) {
      if ($rule['kind'] === CheckRule::KIND_AI) {
        return true;
      }
    }

    return false;
  }

  public function usesAi(): bool
  {
    return $this->aiAnalysis || $this->hasAiChecks();
  }

  /** The analysis and the AI rules without a connector of their own use the schedule's. */
  public function needsScheduleConnector(): bool
  {
    if ($this->isTestTarget()) {
      return false; // The journeys use their own connector.
    }
    if ($this->aiAnalysis) {
      return true;
    }
    foreach ($this->checks as $rule) {
      if ($rule['kind'] === CheckRule::KIND_AI && ($rule['connector'] ?? null) === null) {
        return true;
      }
    }

    return false;
  }

  #[Assert\Callback]
  public function validateAiAndChecks(ExecutionContextInterface $context): void
  {
    $violation = static fn (string $message, string $path) => $context->buildViolation($message)
      ->atPath($path)
      ->setTranslationDomain('messages')
      ->addViolation();

    if ($this->isTestTarget()) {
      return; // Neither verifications nor analysis: normalize() drops them.
    }
    if ($this->aiAnalysis && $this->comparisonMode === self::COMPARE_NONE) {
      $violation('error.schedule_ai_needs_comparison', 'aiAnalysis');
    }
    if ($this->needsScheduleConnector() && $this->aiConnectorId === null) {
      $violation('error.schedule_ai_connector_required', 'aiConnectorId');
    }
    if (count($this->checks) > CheckRule::MAX_RULES) {
      $violation('error.check_too_many', 'checks');
    }
    foreach ($this->getChecks() as $index => $rule) {
      $problem = CheckRule::problem($rule);
      if ($problem !== null) {
        $field = match ($problem) {
          'error.check_path_required', 'error.check_header_required', 'error.check_header_invalid' => 'path',
          'error.check_operator_required' => 'operator',
          default => $rule['kind'] === CheckRule::KIND_PATH && $problem === 'error.check_too_long' && mb_strlen((string) $rule['path']) > CheckRule::MAX_LENGTH ? 'path' : 'value',
        };
        $violation($problem, "checks[$index].$field");
      }
    }
  }

  #[Assert\Callback]
  public function validateTargetAndReference(ExecutionContextInterface $context): void
  {
    $violation = static fn (string $message, string $path) => $context->buildViolation($message)
      ->atPath($path)
      ->setTranslationDomain('messages')
      ->addViolation();

    // What the other steps hold is dropped by normalize().
    if ($this->isJourneyTarget()) {
      if ($this->webJourney === null) {
        $violation('error.schedule_journey_required', 'webJourney');
      }

      return;
    }
    if ($this->isScenarioTarget()) {
      if ($this->scenario === null) {
        $violation('error.schedule_scenario_required', 'scenario');
      }

      return;
    }
    $target = $this->isSourceTarget() ? $this->source : $this->sourceGroup;
    if ($target === null) {
      $this->isSourceTarget()
        ? $violation('error.schedule_source_required', 'source')
        : $violation('error.schedule_collection_required', 'sourceGroup');

      return;
    }
    if ($this->comparisonMode === self::COMPARE_ENVIRONMENT) {
      // Any environment the user sees (the form lists only those); the first one is the collection's default when empty.
      $base = $this->environment ?? $this->getTargetGroup()?->getDefaultEnvironment();
      if ($this->comparedEnvironment === null) {
        $violation('error.schedule_compared_environment_required', 'comparedEnvironment');
      } elseif ($this->comparedEnvironment === $base) {
        $violation('error.schedule_compared_environment_same', 'comparedEnvironment');
      }

      return;
    }
    if ($this->comparisonMode === self::COMPARE_SOURCE) {
      if (!$this->isSourceTarget()) {
        $violation('error.schedule_compared_source_target', 'comparisonMode');
      } elseif ($this->comparedSource === null) {
        $violation('error.schedule_compared_source_required', 'comparedSource');
      } elseif ($this->comparedSource === $this->source) {
        $violation('error.schedule_compared_source_same', 'comparedSource');
      }

      return;
    }
    if ($this->comparisonMode !== self::COMPARE_REFERENCE) {
      return;
    }

    $path = $this->isSourceTarget() ? 'referenceSnapshot' : 'referenceGroupSnapshot';
    $reference = $this->getReference();
    if ($reference === null) {
      $violation('error.schedule_reference_required', $path);
    } elseif (($reference instanceof Snapshot ? $reference->getSource() : $reference->getSourceGroup()) !== $target) {
      $violation('error.schedule_reference_mismatch', $path);
    }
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

  public function recordRun(string $status, ?string $message, SourceGroupSnapshot|Snapshot|null $capture, \DateTimeImmutable $at = new \DateTimeImmutable()): self
  {
    $this->lastRunAt = $at;
    $this->lastStatus = $status;
    $this->lastMessage = $message;
    if ($capture !== null) {
      $this->lastGroupSnapshot = $capture instanceof SourceGroupSnapshot ? $capture : null;
      $this->lastSnapshot = $capture instanceof Snapshot ? $capture : null;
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

  public function getTargetType(): string
  {
    return $this->targetType;
  }

  public function setTargetType(string $targetType): self
  {
    $this->targetType = $targetType;

    return $this;
  }

  public function getSource(): ?Source
  {
    return $this->source;
  }

  public function setSource(?Source $source): self
  {
    $this->source = $source;

    return $this;
  }

  public function getWebJourney(): ?WebJourney
  {
    return $this->webJourney;
  }

  public function setWebJourney(?WebJourney $webJourney): self
  {
    $this->webJourney = $webJourney;

    return $this;
  }

  public function getScenario(): ?Scenario
  {
    return $this->scenario;
  }

  public function setScenario(?Scenario $scenario): self
  {
    $this->scenario = $scenario;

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

  public function getComparisonMode(): string
  {
    return $this->comparisonMode;
  }

  public function setComparisonMode(string $comparisonMode): self
  {
    $this->comparisonMode = $comparisonMode;

    return $this;
  }

  public function getReferenceGroupSnapshot(): ?SourceGroupSnapshot
  {
    return $this->referenceGroupSnapshot;
  }

  public function setReferenceGroupSnapshot(?SourceGroupSnapshot $referenceGroupSnapshot): self
  {
    $this->referenceGroupSnapshot = $referenceGroupSnapshot;

    return $this;
  }

  public function getReferenceSnapshot(): ?Snapshot
  {
    return self::visible($this->referenceSnapshot);
  }

  public function setReferenceSnapshot(?Snapshot $referenceSnapshot): self
  {
    $this->referenceSnapshot = $referenceSnapshot;

    return $this;
  }

  public function getComparedSource(): ?Source
  {
    return $this->comparedSource;
  }

  public function setComparedSource(?Source $comparedSource): self
  {
    $this->comparedSource = $comparedSource;

    return $this;
  }

  public function getEnvironment(): ?Environment
  {
    return $this->environment;
  }

  public function setEnvironment(?Environment $environment): self
  {
    $this->environment = $environment;

    return $this;
  }

  public function getComparedEnvironment(): ?Environment
  {
    return $this->comparedEnvironment;
  }

  public function setComparedEnvironment(?Environment $environment): self
  {
    $this->comparedEnvironment = $environment;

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

  public function isAiAnalysis(): bool
  {
    return $this->aiAnalysis;
  }

  public function setAiAnalysis(bool $aiAnalysis): self
  {
    $this->aiAnalysis = $aiAnalysis;

    return $this;
  }

  public function getAiMode(): string
  {
    return $this->aiMode;
  }

  public function setAiMode(string $aiMode): self
  {
    $this->aiMode = $aiMode;

    return $this;
  }

  public function getAiConnectorId(): ?int
  {
    return $this->aiConnectorId;
  }

  public function setAiConnectorId(?int $aiConnectorId): self
  {
    $this->aiConnectorId = $aiConnectorId;

    return $this;
  }

  public function getAiTokenLimit(): ?int
  {
    return $this->aiTokenLimit;
  }

  public function setAiTokenLimit(?int $aiTokenLimit): self
  {
    $this->aiTokenLimit = $aiTokenLimit;

    return $this;
  }

  public function getNotify(): string
  {
    return $this->notify;
  }

  public function setNotify(string $notify): self
  {
    $this->notify = $notify;

    return $this;
  }

  /** @return list<int> */
  public function getChannelIds(): array
  {
    return $this->channelIds ?? [];
  }

  /** @param list<int|string>|null $channelIds */
  public function setChannelIds(?array $channelIds): self
  {
    $ids = array_values(array_unique(array_map('intval', $channelIds ?? [])));
    $this->channelIds = $ids === [] ? null : $ids;

    return $this;
  }

  /**
   * Whether a run that ended with this status gives the owner a notification;
   * $changes counts its comparisons with a significant difference.
   */
  public function notifiesOf(string $status, int $changes = 0): bool
  {
    return match ($this->notify) {
      self::NOTIFY_NEVER => false,
      self::NOTIFY_PROBLEMS => $status !== self::STATUS_SUCCESS,
      self::NOTIFY_CHANGES => $status !== self::STATUS_SUCCESS || $changes > 0,
      default => true,
    };
  }

  public function getAiLocale(): string
  {
    return $this->aiLocale;
  }

  public function setAiLocale(string $aiLocale): self
  {
    $this->aiLocale = $aiLocale;

    return $this;
  }

  /** @return list<array{kind: string, path: ?string, operator: ?string, value: ?string}> */
  /** Normalized again: rules saved before targets and connectors existed get them. */
  public function getChecks(): array
  {
    return array_map(CheckRule::normalize(...), $this->checks);
  }

  /** @param iterable<array<string, mixed>> $checks Empty rows from the form are dropped. */
  public function setChecks(iterable $checks): self
  {
    $rules = [];
    foreach ($checks as $rule) {
      $rule = CheckRule::normalize((array) $rule);
      if (!CheckRule::isBlank($rule)) {
        $rules[] = $rule;
      }
    }
    $this->checks = $rules;

    return $this;
  }

  /**
   * Adds rules after the schedule's own, such as those the AI suggested for a capture
   * (App\Ai\AiCheckSuggester): only valid ones, without duplicates, up to MAX_RULES.
   *
   * @param list<array<string, mixed>> $rules
   *
   * @return array{added: int, full: bool} full when some could not be added for lack of room
   */
  public function addChecks(array $rules): array
  {
    $checks = $this->getChecks();
    $added = 0;
    $full = false;
    foreach ($rules as $rule) {
      $rule = CheckRule::normalize($rule);
      if (CheckRule::isBlank($rule) || CheckRule::problem($rule) !== null || in_array($rule, $checks, true)) {
        continue;
      }
      if (count($checks) >= CheckRule::MAX_RULES) {
        $full = true;
        break;
      }
      $checks[] = $rule;
      ++$added;
    }
    $this->checks = $checks;

    return ['added' => $added, 'full' => $full];
  }

  public function getLastSnapshot(): ?Snapshot
  {
    return self::visible($this->lastSnapshot);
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
