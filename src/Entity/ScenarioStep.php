<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One step of a scenario: a test of a web journey, or a capture of a source. */
#[ORM\Entity]
#[ORM\Index(name: 'scenario_step_order', columns: ['scenario_id', 'position'])]
class ScenarioStep
{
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

  /** Drops what the kind does not use. */
  public function normalize(): self
  {
    if ($this->isJourney()) {
      $this->source = null;
    } else {
      $this->journey = null;
    }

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
