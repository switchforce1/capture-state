<?php

declare(strict_types=1);

namespace App\Entity;

use App\Scenario\StepExtractions;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One step of a scenario: a test of a web journey, or a capture of a source. */
#[ORM\Entity]
#[ORM\Index(name: 'scenario_step_order', columns: ['scenario_id', 'position'])]
class ScenarioStep
{
  use HasUuid;

  public const KIND_JOURNEY = 'journey';
  public const KIND_CAPTURE = 'capture';
  public const KINDS = [self::KIND_JOURNEY, self::KIND_CAPTURE];

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\ManyToOne(inversedBy: 'steps')]
  #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
  private ?Scenario $scenario = null;

  #[ORM\Column]
  private int $position = 1;

  #[ORM\Column(length: 16)]
  private string $kind = self::KIND_JOURNEY;

  /** The journey tested; null for a capture, or once the journey is deleted (the run then reports it). */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?WebJourney $journey = null;

  /** The source captured; null for a journey, or once the source is deleted. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Source $source = null;

  /** Its name in the variables of the next steps, {{steps.<name>.<value>}}; needed only to hand values on. */
  #[ORM\Column(length: 24, nullable: true)]
  private ?string $name = null;

  /**
   * What the step hands on to the next ones, see StepExtractions.
   *
   * @var list<array{name: string, from: string, path: ?string}>
   */
  #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
  private array $extractions = [];

  /** The extractions as the form wrote them, until Scenario::validateSteps() reads them. */
  private ?string $extractionsText = null;

  public function __construct()
  {
    $this->initializeUuid();
  }

  /** Drops what the kind does not use. */
  public function normalize(): self
  {
    if ($this->isJourney()) {
      $this->source = null;
    } else {
      $this->journey = null;
    }
    if ($this->extractionsText !== null) {
      $this->extractions = StepExtractions::parse($this->extractionsText, $this->kind)[0];
      $this->extractionsText = null;
    }
    $this->name = $this->name === null || trim($this->name) === '' ? null : trim($this->name);

    return $this;
  }

  public function isJourney(): bool
  {
    return $this->kind === self::KIND_JOURNEY;
  }

  /** The journey's name or the source's label, or null once it is deleted. */
  public function getLabel(): ?string
  {
    return $this->isJourney() ? $this->journey?->getName() : $this->source?->getLabel();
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

  /** @return list<array{name: string, from: string, path: ?string}> */
  public function getExtractions(): array
  {
    return $this->extractions;
  }

  /** @param list<array{name: string, from: string, path: ?string}> $extractions */
  public function setExtractions(array $extractions): self
  {
    $this->extractions = $extractions;
    $this->extractionsText = null;

    return $this;
  }

  public function getExtractionsText(): string
  {
    return $this->extractionsText ?? StepExtractions::format($this->extractions);
  }

  public function setExtractionsText(?string $text): self
  {
    $this->extractionsText = (string) $text;

    return $this;
  }

  /** @return list<string> the variables the step hands on, {{steps.<name>.<value>}} */
  public function getVariables(): array
  {
    return $this->name === null ? [] : array_map(fn (array $extraction): string => StepExtractions::variable((string) $this->name, $extraction['name']), $this->extractions);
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

  public function getPosition(): int
  {
    return $this->position;
  }

  public function setPosition(int $position): self
  {
    $this->position = $position;

    return $this;
  }

  public function getKind(): string
  {
    return $this->kind;
  }

  public function setKind(?string $kind): self
  {
    $this->kind = (string) $kind;

    return $this;
  }

  public function getJourney(): ?WebJourney
  {
    return $this->journey;
  }

  public function setJourney(?WebJourney $journey): self
  {
    $this->journey = $journey;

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
}
