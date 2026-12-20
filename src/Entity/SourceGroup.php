<?php

namespace App\Entity;

use App\Repository\SourceGroupRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: SourceGroupRepository::class)]
#[ORM\HasLifecycleCallbacks]
class SourceGroup
{
    use HasComparisonRules;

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

    /** Its environments, the default one first, see Environment. */
    #[ORM\OneToMany(mappedBy: 'sourceGroup', targetEntity: Environment::class)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $environments;

  #[ORM\ManyToOne]
  private ?User $owner = null;

  #[ORM\ManyToOne]
  private ?Team $team = null;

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

  public function getTeam(): ?Team
  {
    return $this->team;
  }

  public function getTeamName(): ?string
  {
    return $this->team?->getName();
  }

  public function getOrganizationName(): ?string
  {
    return $this->organization?->getName();
  }

  public function getOrganization(): ?Organization
  {
    return $this->organization;
  }

  public function assignToOrganization(Organization $organization): void
  {
    if ($this->organization !== null && $this->organization !== $organization) {
      throw new \LogicException('Cette collection de sources est déjà rattachée à une autre organisation.');
    }

    $this->organization = $organization;
  }

  public function assignToTeam(Team $team): void
  {
    if ($this->team !== null && $this->team !== $team) {
      throw new \LogicException('Cette collection de sources est déjà rattachée à un groupe.');
    }

    $this->assignToOrganization($team->getOrganization());
    $this->team = $team;
  }

    public function __construct()
    {
        $this->sources = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->sourceGroupSnapshots = new ArrayCollection();
        $this->environments = new ArrayCollection();
    }

    /** @return Collection<int, Environment> */
    public function getEnvironments(): Collection
    {
        return $this->environments;
    }

    /** The environment used when none is chosen: the first one, or none. */
    public function getDefaultEnvironment(): ?Environment
    {
        return $this->environments->first() ?: null;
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

    public function addEnvironment(Environment $environment): self
    {
        if (!$this->environments->contains($environment)) {
            $this->environments[] = $environment;
            $environment->setSourceGroup($this);
        }

        return $this;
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
