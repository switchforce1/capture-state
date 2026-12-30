<?php

declare(strict_types=1);

namespace App\Entity;

use App\Permission\Restrictable;
use App\Repository\ScenarioRepository;
use App\Scenario\StepExtractions;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A sequence of web journeys and source captures (« scénario »), run in order
 * by App\Scenario\ScenarioExecutor. It belongs to a collection, and the
 * capture_access filter also requires access to the source of each step.
 * With a shared session, the browser's cookies and local storage go from each
 * journey to the next steps, captures of the same site included.
 */
#[ORM\Entity(repositoryClass: ScenarioRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\AssociationOverrides([
  new ORM\AssociationOverride(name: 'visibilityTeams', joinTable: new ORM\JoinTable(name: 'scenario_visibility_team'), joinColumns: [new ORM\JoinColumn(name: 'scenario_id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]),
  new ORM\AssociationOverride(name: 'editingTeams', joinTable: new ORM\JoinTable(name: 'scenario_editing_team'), joinColumns: [new ORM\JoinColumn(name: 'scenario_id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]),
])]
class Scenario implements Restrictable
{
  use HasPermissions;
  use HasUuid;

  /** The first failed step stops the scenario; the next ones are skipped. */
  public const ON_FAILURE_STOP = 'stop';
  /** Every step runs; the scenario fails if one of them failed. */
  public const ON_FAILURE_CONTINUE = 'continue';

  public const MAX_STEPS = 20;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 100)]
  #[Assert\NotBlank]
  #[Assert\Length(max: 100)]
  private ?string $name = null;

  /** Who can see the scenario: those who see its collection and the source of each step, unless it restricts them, see HasPermissions. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
  #[Assert\NotNull]
  private ?SourceGroup $sourceGroup = null;

  /** Who created it. The journeys in plain language use their own owner's connector. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?User $owner = null;

  #[ORM\Column(options: ['default' => false])]
  private bool $sharedSession = false;

  #[ORM\Column(length: 16, options: ['default' => self::ON_FAILURE_STOP])]
  #[Assert\Choice(choices: [self::ON_FAILURE_STOP, self::ON_FAILURE_CONTINUE])]
  private string $onFailure = self::ON_FAILURE_STOP;

  /** @var Collection<int, ScenarioStep> */
  #[ORM\OneToMany(targetEntity: ScenarioStep::class, mappedBy: 'scenario', cascade: ['persist', 'remove'], orphanRemoval: true)]
  #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
  private Collection $steps;

  #[ORM\Column]
  private \DateTimeImmutable $createdAt;

  #[ORM\Column]
  private \DateTimeImmutable $updatedAt;

  public function __construct()
  {
    $this->initializeUuid();
    $this->initializePermissions();
    $this->steps = new ArrayCollection();
    $this->createdAt = new \DateTimeImmutable();
    $this->updatedAt = new \DateTimeImmutable();
  }

  #[ORM\PreUpdate]
  public function touch(): void
  {
    $this->updatedAt = new \DateTimeImmutable();
  }

  /** Numbers the steps in their order and drops what their kind does not use. Call it once the form is valid. */
  public function normalize(): self
  {
    $position = 0;
    foreach ($this->steps as $step) {
      $step->setPosition(++$position)->normalize();
    }

    return $this;
  }

  #[Assert\Callback]
  public function validateSteps(ExecutionContextInterface $context): void
  {
    $violation = static fn (string $message, string $path, array $parameters = []) => $context->buildViolation($message, $parameters)
      ->atPath($path)
      ->setTranslationDomain('messages')
      ->addViolation();

    if ($this->steps->isEmpty()) {
      $violation('scenario.error.steps_required', 'steps');
    } elseif ($this->steps->count() > self::MAX_STEPS) {
      $violation('scenario.error.too_many_steps', 'steps', ['max' => self::MAX_STEPS]);
    }
    $names = [];
    foreach (array_values($this->steps->toArray()) as $index => $step) {
      if (!in_array($step->getKind(), ScenarioStep::KINDS, true)) {
        $violation('scenario.error.kind_required', "steps[$index].kind");
      } elseif ($step->isJourney() && $step->getJourney() === null) {
        $violation('scenario.error.journey_required', "steps[$index].journey");
      } elseif (!$step->isJourney() && $step->getSource() === null) {
        $violation('scenario.error.source_required', "steps[$index].source");
      }
      $name = $step->getName() === null ? '' : trim($step->getName());
      [$extractions, $problems] = StepExtractions::parse($step->getExtractionsText(), $step->getKind());
      foreach ($problems as $problem) {
        $violation($problem['key'], "steps[$index].extractionsText", ['line' => $problem['line'], 'max' => StepExtractions::MAX_PER_STEP]);
      }
      if ($name !== '' && preg_match('/^'.StepExtractions::NAME_PATTERN.'$/', $name) !== 1) {
        $violation('scenario.error.step_name_invalid', "steps[$index].name");
      } elseif ($name !== '' && isset($names[strtolower($name)])) {
        $violation('scenario.error.step_name_taken', "steps[$index].name");
      } elseif ($name === '' && $extractions !== []) {
        $violation('scenario.error.step_name_required', "steps[$index].name");
      }
      $names[strtolower($name)] = true;
    }
  }

  public function stopsOnFailure(): bool
  {
    return $this->onFailure === self::ON_FAILURE_STOP;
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

  public function getPermissionParent(): ?Restrictable
  {
    return $this->sourceGroup;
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

  public function isSharedSession(): bool
  {
    return $this->sharedSession;
  }

  public function setSharedSession(bool $sharedSession): self
  {
    $this->sharedSession = $sharedSession;

    return $this;
  }

  public function getOnFailure(): string
  {
    return $this->onFailure;
  }

  public function setOnFailure(string $onFailure): self
  {
    $this->onFailure = $onFailure;

    return $this;
  }

  /** @return Collection<int, ScenarioStep> */
  public function getSteps(): Collection
  {
    return $this->steps;
  }

  public function addStep(ScenarioStep $step): self
  {
    if (!$this->steps->contains($step)) {
      $this->steps->add($step);
      $step->setScenario($this)->setPosition($this->steps->count());
    }

    return $this;
  }

  public function removeStep(ScenarioStep $step): self
  {
    $this->steps->removeElement($step);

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
