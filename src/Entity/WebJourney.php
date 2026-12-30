<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WebJourneyRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A journey on the website of a "web page" source (« parcours ») : JavaScript
 * code run in the sandbox against a real browser, or a description in plain
 * language that the AI follows step by step. Each test is a WebJourneyRun, see
 * App\Journey\JourneyTester.
 */
#[ORM\Entity(repositoryClass: WebJourneyRepository::class)]
#[ORM\HasLifecycleCallbacks]
class WebJourney
{
  use HasUuid;

  public const MODE_SCRIPT = 'script';
  public const MODE_AI = 'ai';

  public const MAX_SCRIPT_LENGTH = 20000;

  /** Visual regression, see App\Journey\Visual\VisualCheck: not compared, compared and shown, or a failure beyond the threshold. */
  public const VISUAL_OFF = 'off';
  public const VISUAL_REPORT = 'report';
  public const VISUAL_FAIL = 'fail';
  public const VISUALS = [self::VISUAL_OFF, self::VISUAL_REPORT, self::VISUAL_FAIL];
  public const DEFAULT_VISUAL_THRESHOLD = 1.0;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 100)]
  #[Assert\NotBlank]
  #[Assert\Length(max: 100)]
  private ?string $name = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
  #[Assert\NotNull]
  private ?Source $source = null;

  #[ORM\Column(length: 16)]
  #[Assert\Choice(choices: [self::MODE_SCRIPT, self::MODE_AI])]
  private string $mode = self::MODE_SCRIPT;

  /** The JavaScript code, or the description given to the AI. */
  #[ORM\Column(type: 'text')]
  #[Assert\NotBlank]
  #[Assert\Length(max: self::MAX_SCRIPT_LENGTH)]
  private ?string $script = null;

  /** The owner's connector that follows a description (table ai_connector). */
  #[ORM\Column(nullable: true)]
  private ?int $aiConnectorId = null;

  /** Whose connector the AI runs use. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?User $owner = null;

  #[ORM\Column(length: 8, options: ['default' => self::VISUAL_OFF])]
  #[Assert\Choice(choices: self::VISUALS)]
  private string $visualCheck = self::VISUAL_OFF;

  /** The share of pixels, in percent, that a step's screenshot may change before it counts as a regression. */
  #[ORM\Column(options: ['default' => self::DEFAULT_VISUAL_THRESHOLD])]
  #[Assert\Range(min: 0, max: 100)]
  private float $visualThreshold = self::DEFAULT_VISUAL_THRESHOLD;

  /**
   * The test whose screenshots the next ones are compared with, chosen on the journey's page;
   * the latest passed test when null. Kept by WebJourneyRunRepository::prune().
   */
  #[ORM\ManyToOne(targetEntity: WebJourneyRun::class)]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?WebJourneyRun $referenceRun = null;

  /**
   * In JavaScript: when an action fails on an element, the AI of the connector aiConnectorId chooses
   * the element to use in its place (JourneyRunner::MAX_HEALS per test, each marked in the history).
   */
  #[ORM\Column(options: ['default' => false])]
  private bool $selfHeal = false;

  /** The description in plain language this code was converted from, see JourneyScriptConverter; given to the AI that repairs. */
  #[ORM\Column(type: 'text', nullable: true)]
  #[Assert\Length(max: self::MAX_SCRIPT_LENGTH)]
  private ?string $goal = null;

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

  /** Drops what the mode does not use. Call it once the form is valid. */
  public function normalize(): self
  {
    // In JavaScript, the connector only repairs.
    if ($this->mode !== self::MODE_AI && !$this->selfHeal) {
      $this->aiConnectorId = null;
    }
    if ($this->mode === self::MODE_AI) {
      $this->selfHeal = false;
    }

    return $this;
  }

  public function isAi(): bool
  {
    return $this->mode === self::MODE_AI;
  }

  #[Assert\Callback]
  public function validateSourceAndMode(ExecutionContextInterface $context): void
  {
    if ($this->source !== null && $this->source->getType() !== SourceType::WEB_PAGE) {
      $context->buildViolation('journey.error.source_not_web_page')
        ->atPath('source')
        ->setTranslationDomain('messages')
        ->addViolation();
    }
    if (($this->mode === self::MODE_AI || $this->selfHeal) && $this->aiConnectorId === null) {
      $context->buildViolation('journey.error.connector_required')
        ->atPath('aiConnectorId')
        ->setTranslationDomain('messages')
        ->addViolation();
    }
  }

  public function __toString(): string
  {
    return (string) $this->name;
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
    $this->name = $name === null ? null : trim($name);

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

  public function getMode(): string
  {
    return $this->mode;
  }

  public function setMode(string $mode): self
  {
    $this->mode = $mode;

    return $this;
  }

  public function getScript(): ?string
  {
    return $this->script;
  }

  public function setScript(?string $script): self
  {
    $this->script = $script;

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

  public function getVisualCheck(): string
  {
    return $this->visualCheck;
  }

  public function setVisualCheck(string $visualCheck): self
  {
    $this->visualCheck = $visualCheck;

    return $this;
  }

  public function hasVisualCheck(): bool
  {
    return $this->visualCheck !== self::VISUAL_OFF;
  }

  public function getVisualThreshold(): float
  {
    return $this->visualThreshold;
  }

  public function setVisualThreshold(?float $visualThreshold): self
  {
    $this->visualThreshold = $visualThreshold ?? self::DEFAULT_VISUAL_THRESHOLD;

    return $this;
  }

  public function getReferenceRun(): ?WebJourneyRun
  {
    return $this->referenceRun;
  }

  public function setReferenceRun(?WebJourneyRun $referenceRun): self
  {
    $this->referenceRun = $referenceRun;

    return $this;
  }

  public function isSelfHeal(): bool
  {
    return $this->selfHeal;
  }

  public function setSelfHeal(bool $selfHeal): self
  {
    $this->selfHeal = $selfHeal;

    return $this;
  }

  public function getGoal(): ?string
  {
    return $this->goal;
  }

  public function setGoal(?string $goal): self
  {
    $this->goal = $goal;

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

  public function getCreatedAt(): \DateTimeImmutable
  {
    return $this->createdAt;
  }

  public function getUpdatedAt(): \DateTimeImmutable
  {
    return $this->updatedAt;
  }
}
