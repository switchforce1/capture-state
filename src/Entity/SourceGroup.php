<?php

namespace App\Entity;

use App\Permission\Restrictable;
use App\Permission\Scope;
use App\Repository\SourceGroupRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: SourceGroupRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\AssociationOverrides([
  new ORM\AssociationOverride(name: 'editingTeams', joinTable: new ORM\JoinTable(name: 'source_group_editing_team'), joinColumns: [new ORM\JoinColumn(name: 'source_group_id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]),
])]
class SourceGroup implements Restrictable
{
    use HasComparisonRules;
    use HasEditing;
    use HasUuid;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\Column(type: 'string', length: 255)]
    private $name;

    #[ORM\Column(type: 'text', nullable: true)]
    private $description;

    #[ORM\Column(type: 'datetime_immutable')]
    private $createdAt;

    /**
     * Days the captures of the collection are kept, see App\Retention\CaptureRetention; null keeps them all.
     */
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Assert\Range(min: 1, max: self::MAX_RETENTION_DAYS)]
    private ?int $retentionDays = null;

    public const MAX_RETENTION_DAYS = 3650;

    #[ORM\Column(type: 'datetime_immutable')]
    private $updatedAt;

    #[ORM\OneToMany(mappedBy: 'sourceGroup', targetEntity: Source::class)]
    private $sources;

    #[ORM\OneToMany(mappedBy: 'sourceGroup', targetEntity: SourceGroupSnapshot::class, orphanRemoval: true)]
    private $sourceGroupSnapshots;

    /** @var Collection<int, SourceFolder> every folder, at any depth, see SourceFolder */
    #[ORM\OneToMany(mappedBy: 'sourceGroup', targetEntity: SourceFolder::class)]
    #[ORM\OrderBy(['name' => 'ASC'])]
    private Collection $folders;

    /** The environment its captures use when none is chosen, see Environment; none sends its sources as they are. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Environment $defaultEnvironment = null;

  #[ORM\ManyToOne]
  private ?User $owner = null;

  /**
   * The groups of its organization it is shared with; none shares it with all of it. A group cannot be
   * deleted while it is here: the collection would open.
   *
   * @var Collection<int, Team>
   */
  #[ORM\ManyToMany(targetEntity: Team::class)]
  #[ORM\JoinTable(name: 'source_group_team')]
  #[ORM\JoinColumn(name: 'source_group_id', onDelete: 'CASCADE')]
  #[ORM\InverseJoinColumn(name: 'team_id')]
  private Collection $teams;

  #[ORM\ManyToOne(inversedBy: 'sourceGroups')]
  private ?Organization $organization = null;

  public function getOwner(): ?User
  {
    return $this->owner;
  }

  public function setOwner(User $owner): void
  {
    $this->owner = $owner;
  }

  /** @return list<Team> by name */
  public function getTeams(): array
  {
    return self::sorted($this->teams);
  }

  public function getTeamName(): ?string
  {
    return $this->teams->isEmpty() ? null : implode(', ', array_map(static fn (Team $team): string => $team->getName(), $this->getTeams()));
  }

  public function getOrganizationName(): ?string
  {
    return $this->organization?->getName();
  }

  public function getOrganization(): ?Organization
  {
    return $this->organization;
  }

  /** Its organization or group; without one, its owner's only. */
  public function getVisibility(): string
  {
    return match (true) {
      $this->organization === null => Scope::PRIVATE,
      $this->teams->isEmpty() => Scope::ORGANIZATION,
      default => Scope::TEAM,
    };
  }

  public function getVisibilityTeams(): array
  {
    return $this->getTeams();
  }

  /** Shares it with an organization, or some of its groups only; null keeps it to its owner. Unlike assignTo*(), replaces the former sharing. */
  public function shareWith(?Organization $organization, Team ...$teams): self
  {
    foreach ($teams as $team) {
      if ($team->getOrganization() !== $organization) {
        throw new \InvalidArgumentException('A collection is shared with groups of one organization.');
      }
    }
    $this->organization = $organization;
    self::replace($this->teams, $teams);

    return $this;
  }

  public function getPermissionParent(): ?Restrictable
  {
    return null;
  }

  public function getPermissionCollection(): ?SourceGroup
  {
    return $this;
  }

  public function assignToOrganization(Organization $organization): void
  {
    if ($this->organization !== null && $this->organization !== $organization) {
      throw new \LogicException('Cette collection de sources est déjà rattachée à une autre organisation.');
    }

    $this->organization = $organization;
  }

  /** Adds one of its organization's groups; the first one takes it from the rest of the organization. */
  public function assignToTeam(Team $team): void
  {
    $this->assignToOrganization($team->getOrganization());
    if (!$this->teams->contains($team)) {
      $this->teams->add($team);
    }
  }

    public function __construct()
    {
        $this->initializeUuid();
        $this->initializeEditing();
        $this->teams = new ArrayCollection();
        $this->sources = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->sourceGroupSnapshots = new ArrayCollection();
        $this->folders = new ArrayCollection();
    }

    /** @return Collection<int, SourceFolder> every folder, at any depth */
    public function getFolders(): Collection
    {
        return $this->folders;
    }

    /** @return list<SourceFolder> the folders at its root, by name */
    public function getRootFolders(): array
    {
        return array_values(array_filter($this->folders->toArray(), static fn (SourceFolder $folder): bool => $folder->getParent() === null));
    }

    /** @return list<Source> the sources outside any folder, by name */
    public function getRootSources(): array
    {
        $sources = array_values(array_filter($this->sources->toArray(), static fn (Source $source): bool => $source->getFolder() === null));
        usort($sources, static fn (Source $a, Source $b): int => strnatcasecmp((string) $a->getLabel(), (string) $b->getLabel()));

        return $sources;
    }

    /** @internal SourceFolder's constructor */
    public function addFolder(SourceFolder $folder): self
    {
        if (!$this->folders->contains($folder)) {
            $this->folders->add($folder);
        }

        return $this;
    }

    /** @internal App\Folder\SourceFolders::delete() */
    public function removeFolder(SourceFolder $folder): self
    {
        $this->folders->removeElement($folder);

        return $this;
    }

    /** The environment used when none is chosen, or none. */
    public function getDefaultEnvironment(): ?Environment
    {
        return $this->defaultEnvironment;
    }

    public function setDefaultEnvironment(?Environment $environment): self
    {
        $this->defaultEnvironment = $environment;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getRetentionDays(): ?int
    {
        return $this->retentionDays;
    }

    public function setRetentionDays(?int $retentionDays): self
    {
        $this->retentionDays = $retentionDays;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

  #[ORM\PreUpdate]
  public function refreshUpdatedAt(): void
  {
    $this->updatedAt = new \DateTimeImmutable();
  }

    /**
     * @return Collection<int, Source>
     */
    public function getSources(): Collection
    {
        return $this->sources;
    }

    public function addSource(Source $source): self
    {
        if (!$this->sources->contains($source)) {
            $this->sources[] = $source;
            $source->setSourceGroup($this);
        }

        return $this;
    }

    public function removeSource(Source $source): self
    {
        if ($this->sources->removeElement($source)) {
            // set the owning side to null (unless already changed)
            if ($source->getSourceGroup() === $this) {
                $source->setSourceGroup(null);
            }
        }

        return $this;
    }

    public function __toString(): string
    {
        return $this->getName();
    }

    /**
     * @return Collection<int, SourceGroupSnapshot>
     */
    public function getSourceGroupSnapshots(): Collection
    {
        return $this->sourceGroupSnapshots;
    }

    public function addSourceGroupSnapshot(SourceGroupSnapshot $sourceGroupSnapshot): self
    {
        if (!$this->sourceGroupSnapshots->contains($sourceGroupSnapshot)) {
            $this->sourceGroupSnapshots[] = $sourceGroupSnapshot;
            $sourceGroupSnapshot->setSourceGroup($this);
        }

        return $this;
    }

    public function removeSourceGroupSnapshot(SourceGroupSnapshot $sourceGroupSnapshot): self
    {
        if ($this->sourceGroupSnapshots->removeElement($sourceGroupSnapshot)) {
            // set the owning side to null (unless already changed)
            if ($sourceGroupSnapshot->getSourceGroup() === $this) {
                $sourceGroupSnapshot->setSourceGroup(null);
            }
        }

        return $this;
    }
}
