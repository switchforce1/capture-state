<?php
declare(strict_types=1);

namespace App\Entity;

use App\Repository\ComparisonRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity(repositoryClass: ComparisonRepository::class)]
class Comparison
{
    use HasUuid;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $reason;

    #[ORM\Column(type: 'datetime_immutable')]
    private $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private $updatedAt;

    /** Source of the first capture; the second one may come from another source. */
    #[ORM\ManyToOne(targetEntity: Source::class, inversedBy: 'comparisons')]
    #[ORM\JoinColumn(nullable: false)]
    private $source;

    /** Form only: source chosen for the second capture, null for the same as the first. */
    private ?Source $snapshot2Source = null;

    #[ORM\ManyToOne(targetEntity: Snapshot::class)]
    #[ORM\JoinColumn(nullable: false)]
    private $snapshot1;

    #[ORM\ManyToOne(targetEntity: Snapshot::class)]
    #[ORM\JoinColumn(nullable: false)]
    private $snapshot2;

    #[ORM\Column(type: 'text', nullable: true)]
    private $mainData;

    #[ORM\Column(type: 'text', nullable: true)]
    private $revertData;

    /** Differences set aside by the comparison rules when it was computed, see ComparisonRules. */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $ignoredDifferences = null;

    /**
     * Changes that break a client of a JSON API, see ComparisonBuilder::breaking():
     * fields removed and types changed. Null for HTML and XML, and before it was counted.
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $breakingChanges = null;

    public function __construct()
    {
        $this->initializeUuid();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }


    public function getId(): ?int
    {
        return $this->id;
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

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function setReason(?string $reason): self
    {
        $this->reason = $reason;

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

    /** The source of the second capture: the one chosen, else the capture's own. */
    public function getSnapshot2Source(): ?Source
    {
        return $this->snapshot2Source ?? $this->snapshot2?->getSource();
    }

    public function setSnapshot2Source(?Source $source): self
    {
        $this->snapshot2Source = $source;

        return $this;
    }

    /** Each capture belongs to the source chosen for it; the second defaults to the first source. */
    #[Assert\Callback]
    public function validateSnapshotSources(ExecutionContextInterface $context): void
    {
        $expected = [
            'snapshot1' => [$this->snapshot1, $this->source],
            'snapshot2' => [$this->snapshot2, $this->snapshot2Source ?? $this->source],
        ];
        foreach ($expected as $path => [$snapshot, $source]) {
            if ($snapshot instanceof Snapshot && $source !== null && $snapshot->getSource() !== $source) {
                $context->buildViolation('error.comparison_snapshot_source_mismatch')
                    ->atPath($path)
                    ->setTranslationDomain('messages')
                    ->addViolation();
            }
        }
    }

    public function getSnapshot1(): ?Snapshot
    {
        return $this->snapshot1;
    }

    public function setSnapshot1(?Snapshot $snapshot1): self
    {
        $this->snapshot1 = $snapshot1;

        return $this;
    }

    public function getSnapshot2(): ?Snapshot
    {
        return $this->snapshot2;
    }

    public function setSnapshot2(?Snapshot $snapshot2): self
    {
        $this->snapshot2 = $snapshot2;

        return $this;
    }

    public function getMainData(): ?string
    {
        return $this->mainData;
    }

    public function setMainData(?string $mainData): self
    {
        $this->mainData = $mainData;

        return $this;
    }

    public function getRevertData(): ?string
    {
        return $this->revertData;
    }

    public function setRevertData(?string $revertData): self
    {
        $this->revertData = $revertData;

        return $this;
    }

    public function getIgnoredDifferences(): ?int
    {
        return $this->ignoredDifferences;
    }

    public function setIgnoredDifferences(?int $count): self
    {
        $this->ignoredDifferences = $count;

        return $this;
    }

    public function getBreakingChanges(): ?int
    {
        return $this->breakingChanges;
    }

    public function setBreakingChanges(?int $count): self
    {
        $this->breakingChanges = $count;

        return $this;
    }

    public function isBreaking(): bool
    {
        return $this->breakingChanges > 0;
    }

    /**
     * Whether a significant difference is left once the rules are applied: what
     * schedules, notifications, analyses and the API rely on.
     */
    public function isChanged(): bool
    {
        return !in_array(trim((string) $this->mainData), ['', '[]', '{}'], true);
    }
}
