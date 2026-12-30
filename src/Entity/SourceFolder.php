<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SourceFolderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A folder of a collection of sources (« dossier »), to organize its sources;
 * folders nest up to MAX_DEPTH levels (folder, subfolder, sub-subfolder). It only arranges the display: captures,
 * comparisons and schedules still work on the whole collection or on a source.
 * Created, renamed, moved and deleted through App\Folder\SourceFolders.
 */
#[ORM\Entity(repositoryClass: SourceFolderRepository::class)]
#[ORM\Table(name: 'source_folder')]
#[ORM\HasLifecycleCallbacks]
class SourceFolder implements \Stringable
{
  use HasUuid;

  public const int MAX_DEPTH = 3;
  public const int MAX_NAME_LENGTH = 100;
  public const int MAX_PER_COLLECTION = 200;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: self::MAX_NAME_LENGTH)]
  private string $name;

  #[ORM\ManyToOne(inversedBy: 'folders')]
  #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
  private SourceGroup $sourceGroup;

  /** Null at the root of the collection. */
  #[ORM\ManyToOne(inversedBy: 'children')]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?SourceFolder $parent = null;

  /** @var Collection<int, SourceFolder> */
  #[ORM\OneToMany(mappedBy: 'parent', targetEntity: SourceFolder::class)]
  #[ORM\OrderBy(['name' => 'ASC'])]
  private Collection $children;

  /** @var Collection<int, Source> */
  #[ORM\OneToMany(mappedBy: 'folder', targetEntity: Source::class)]
  #[ORM\OrderBy(['label' => 'ASC'])]
  private Collection $sources;

  #[ORM\Column]
  private \DateTimeImmutable $createdAt;

  #[ORM\Column]
  private \DateTimeImmutable $updatedAt;

  public function __construct(SourceGroup $sourceGroup, string $name, ?SourceFolder $parent = null)
  {
    $this->initializeUuid();
    $this->sourceGroup = $sourceGroup;
    $this->name = $name;
    $this->parent = $parent;
    $this->children = new ArrayCollection();
    $this->sources = new ArrayCollection();
    $this->createdAt = new \DateTimeImmutable();
    $this->updatedAt = $this->createdAt;
    $sourceGroup->addFolder($this);
    $parent?->children->add($this);
  }

  #[ORM\PreUpdate]
  public function touch(): void
  {
    $this->updatedAt = new \DateTimeImmutable();
  }

  /** Its path from the root of the collection: « API / v2 / Users ». */
  public function __toString(): string
  {
    return implode(' / ', array_map(static fn (SourceFolder $folder): string => $folder->getName(), $this->getLineage()));
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getName(): string
  {
    return $this->name;
  }

  public function rename(string $name): self
  {
    $this->name = $name;

    return $this;
  }

  public function getSourceGroup(): SourceGroup
  {
    return $this->sourceGroup;
  }

  public function getParent(): ?SourceFolder
  {
    return $this->parent;
  }

  /** Moves it under another folder of the same collection, or to its root. */
  public function moveTo(?SourceFolder $parent): self
  {
    $this->parent?->children->removeElement($this);
    $this->parent = $parent;
    $parent?->children->add($this);

    return $this;
  }

  /** @return Collection<int, SourceFolder> */
  public function getChildren(): Collection
  {
    return $this->children;
  }

  /** @return Collection<int, Source> */
  public function getSources(): Collection
  {
    return $this->sources;
  }

  /** @internal Source::setFolder() keeps both sides in step. */
  public function attachSource(Source $source): void
  {
    if (!$this->sources->contains($source)) {
      $this->sources->add($source);
    }
  }

  /** @internal */
  public function detachSource(Source $source): void
  {
    $this->sources->removeElement($source);
  }

  /** @return list<SourceFolder> from the root to this folder */
  public function getLineage(): array
  {
    $lineage = [];
    for ($folder = $this; $folder !== null && count($lineage) <= self::MAX_DEPTH * 2; $folder = $folder->parent) {
      array_unshift($lineage, $folder);
    }

    return $lineage;
  }

  /** 1 at the root of the collection. */
  public function getDepth(): int
  {
    return count($this->getLineage());
  }

  /** Levels below it, itself included: 1 without subfolders. */
  public function getHeight(): int
  {
    $height = 0;
    foreach ($this->children as $child) {
      $height = max($height, $child->getHeight());
    }

    return $height + 1;
  }

  /** Whether $folder is this folder or one of its subfolders, at any depth. */
  public function contains(SourceFolder $folder): bool
  {
    return in_array($this, $folder->getLineage(), true);
  }

  /** Sources of this folder and of its subfolders. */
  public function countSources(): int
  {
    $count = $this->sources->count();
    foreach ($this->children as $child) {
      $count += $child->countSources();
    }

    return $count;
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
