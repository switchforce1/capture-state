<?php

namespace App\Entity;

use App\Repository\TagRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/** A label on sources. Whom it is for and who changes it: App\Tag\TagAccess. */
#[ORM\Entity(repositoryClass: TagRepository::class)]
class Tag
{
    use HasUuid;

  /** Who created it, as they were then. */
  public const string BY_MEMBER = 'member';
  public const string BY_ORGANIZATION_ADMIN = 'organization_admin';
  public const string BY_ADMINISTRATOR = 'administrator';

  /** getSharing(), beside organization:<uuid> and team:<uuid>. */
  public const string EVERYONE = 'everyone';
  public const string PRIVATE = 'private';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\Column(type: 'string', length: 255)]
    private $label;

    #[ORM\Column(type: 'text', nullable: true)]
    private $description;

    #[ORM\ManyToMany(targetEntity: Source::class, mappedBy: 'tags')]
    private $sources;

  #[ORM\ManyToOne]
  private ?User $owner = null;

  #[ORM\Column(length: 20, options: ['default' => self::BY_MEMBER])]
  private string $origin = self::BY_MEMBER;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Organization $organization = null;

  /** One group of its organization, null for all of it. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Team $team = null;

  public function getOrigin(): string
  {
    return $this->origin;
  }

  public function getOrganization(): ?Organization
  {
    return $this->organization;
  }

  public function getTeam(): ?Team
  {
    return $this->team;
  }

  /** Through TagAccess::share(), which checks who may. */
  public function shareWith(Organization|Team|null $target, string $origin): void
  {
    $this->team = $target instanceof Team ? $target : null;
    $this->organization = $target instanceof Team ? $target->getOrganization() : $target;
    $this->origin = $origin;
  }

  /** An application administrator's, not kept to an organization. */
  public function isForEveryone(): bool
  {
    return $this->origin === self::BY_ADMINISTRATOR && $this->organization === null;
  }

  public function getSharing(): string
  {
    return match (true) {
      $this->team !== null => 'team:'.$this->team->getUuid(),
      $this->organization !== null => 'organization:'.$this->organization->getUuid(),
      default => $this->isForEveryone() ? self::EVERYONE : self::PRIVATE,
    };
  }

  public function getOwner(): ?User
  {
    return $this->owner;
  }

  public function setOwner(User $owner): void
  {
    $this->owner = $owner;
  }

    public function __construct()
    {
        $this->initializeUuid();
        $this->sources = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(string $label): self
    {
        $this->label = $label;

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
            $source->addTag($this);
        }

        return $this;
    }

    public function removeSource(Source $source): self
    {
        if ($this->sources->removeElement($source)) {
            $source->removeTag($this);
        }

        return $this;
    }

    public function __toString()
    {
        return $this->getLabel();
    }
}
