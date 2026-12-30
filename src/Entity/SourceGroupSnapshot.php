<?php

namespace App\Entity;

use App\Repository\SourceGroupSnapshotRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: SourceGroupSnapshotRepository::class)]
class SourceGroupSnapshot
{
    use HasUuid;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $name;

    #[ORM\Column(type: 'string', length: 255)]
    private $code;

    #[ORM\ManyToOne(targetEntity: SourceGroup::class, inversedBy: 'sourceGroupSnapshots')]
    #[ORM\JoinColumn(nullable: false)]
    private $sourceGroup;

    #[ORM\OneToMany(mappedBy: 'sourceGroupSnapshot', targetEntity: Snapshot::class)]
    private $snapshots;


    /** The environment the capture was taken in, null once deleted or without one; its name stays. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Environment $environment = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $environmentName = null;
    public function __construct()
    {
        $this->initializeUuid();
        $this->code = (string) Uuid::v4();
        $this->snapshots = new ArrayCollection();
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

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(string $code): self
    {
        $this->code = $code;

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

    /**
     * @return Collection<int, Snapshot>
     */
    public function getSnapshots(): Collection
    {
        return $this->snapshots;
    }

    public function addSnapshot(Snapshot $snapshot): self
    {
        if (!$this->snapshots->contains($snapshot)) {
            $this->snapshots[] = $snapshot;
            $snapshot->setSourceGroupSnapshot($this);
        }

        return $this;
    }

    public function removeSnapshot(Snapshot $snapshot): self
    {
        if ($this->snapshots->removeElement($snapshot)) {
            // set the owning side to null (unless already changed)
            if ($snapshot->getSourceGroupSnapshot() === $this) {
                $snapshot->setSourceGroupSnapshot(null);
            }
        }

        return $this;
    }

    public function __toString(): string
    {
        return $this->getSourceGroup()->getName() . ': => ' . $this->getName(). ' -> ' . $this->getCode();
    }

    public function getEnvironment(): ?Environment
    {
        return $this->environment;
    }

    public function getEnvironmentName(): ?string
    {
        return $this->environmentName;
    }

    /** Records the environment, and its name for when it is deleted. */
    public function setEnvironment(?Environment $environment): self
    {
        $this->environment = $environment;
        $this->environmentName = $environment?->getName();

        return $this;
    }
}
