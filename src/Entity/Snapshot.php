<?php

namespace App\Entity;

use App\Formatter\DateTimeFormatter;
use App\Permission\Restrictable;
use App\Repository\SnapshotRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: SnapshotRepository::class)]
#[ORM\AssociationOverrides([
  new ORM\AssociationOverride(name: 'visibilityTeams', joinTable: new ORM\JoinTable(name: 'snapshot_visibility_team'), joinColumns: [new ORM\JoinColumn(name: 'snapshot_id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]),
  new ORM\AssociationOverride(name: 'editingTeams', joinTable: new ORM\JoinTable(name: 'snapshot_editing_team'), joinColumns: [new ORM\JoinColumn(name: 'snapshot_id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]),
])]
class Snapshot implements Restrictable
{
    use HasPermissions;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\Column(type: 'string', nullable: false)]
    private string $uuid;

    #[ORM\Column(type: 'datetime_immutable')]
    private $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private $updatedAt;

    #[ORM\Column(type: 'json', nullable: true)]
    private $data = [];

    #[ORM\Column(type: 'text', nullable: true)]
    private $rawData;

    /** HTTP status of the response; null for captures taken before it was recorded. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $statusCode = null;

    /** Time to receive the whole response, in milliseconds; null for captures taken before it was recorded. */
    #[ORM\Column(nullable: true)]
    private ?int $durationMs = null;

    /** Size of the response content, in bytes; null for captures taken before it was recorded. */
    #[ORM\Column(nullable: true)]
    private ?int $size = null;

    /**
     * Response headers, lowercase name => values, as received.
     *
     * @var array<string, list<string>>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $responseHeaders = null;

    /**
     * Outcome of each verification run on this capture by a schedule, see App\Check\ScheduleChecker.
     *
     * @var list<array{rule: array<string, mixed>, passed: bool, actual: ?string, reason: ?string}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $checkResults = null;

    /**
     * SHA-256 of the source type and the exact response content, see App\Builder\SnapshotDeduplicator::hash();
     * null for captures taken before it was recorded.
     */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $contentHash = null;

    /**
     * Whether the response (content, status, compared headers) is the same as the capture of the source
     * just before; null when it was not checked.
     */
    #[ORM\Column(type: 'boolean', nullable: true)]
    private ?bool $unchanged = null;

    /**
     * The capture that holds the content when this one has the same: its own rawData and data are then null.
     * Always the first capture of the run of identical contents, never one that shares itself.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Snapshot $payloadSnapshot = null;

    #[ORM\ManyToOne(targetEntity: Source::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Source $source = null;

    #[ORM\ManyToOne(targetEntity: SourceGroupSnapshot::class, inversedBy: 'snapshots')]
    #[ORM\JoinColumn(nullable: true)]
    private $sourceGroupSnapshot;

    /**
     * Snapshot constructor.
     */

    /** The environment the capture was taken in, null once deleted or without one; its name stays. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Environment $environment = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $environmentName = null;

    /** Who captured it; without one, it is its collection's owner's, see App\Permission\Permissions. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $owner = null;

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): self
    {
        $this->owner = $owner;

        return $this;
    }

    public function getPermissionParent(): ?Restrictable
    {
        return $this->source;
    }

    public function __construct()
    {
        $this->initializePermissions();
        $this->uuid = Uuid::v4()->toRfc4122();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUuid(): string
    {
        return $this->uuid;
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

    public function getData(): ?array
    {
        return $this->payloadSnapshot !== null ? $this->payloadSnapshot->getData() : $this->data;
    }

    public function setData(?array $data): self
    {
        $this->data = $data;

        return $this;
    }

    public function getRawData(): ?string
    {
        return $this->payloadSnapshot !== null ? $this->payloadSnapshot->getRawData() : $this->rawData;
    }

    public function setRawData(string $rawData): self
    {
        $this->rawData = $rawData;

        return $this;
    }

    public function getContentHash(): ?string
    {
        return $this->contentHash;
    }

    public function setContentHash(?string $contentHash): self
    {
        $this->contentHash = $contentHash;

        return $this;
    }

    public function isUnchanged(): ?bool
    {
        return $this->unchanged;
    }

    public function setUnchanged(?bool $unchanged): self
    {
        $this->unchanged = $unchanged;

        return $this;
    }

    public function getPayloadSnapshot(): ?Snapshot
    {
        return $this->payloadSnapshot;
    }

    /**
     * Shares the content of $owner, which holds the same: this capture no longer stores its own copy.
     */
    public function sharePayloadOf(Snapshot $owner): self
    {
        $owner = $owner->payloadSnapshot ?? $owner;
        if ($owner === $this) {
            return $this;
        }
        $this->payloadSnapshot = $owner;
        $this->rawData = null;
        $this->data = null;

        return $this;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function setStatusCode(?int $statusCode): self
    {
        $this->statusCode = $statusCode;

        return $this;
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    public function setDurationMs(?int $durationMs): self
    {
        $this->durationMs = $durationMs;

        return $this;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function setSize(?int $size): self
    {
        $this->size = $size;

        return $this;
    }

    /** Whether the source answered with a success or a redirection: what the availability counts. */
    public function isAvailable(): bool
    {
        return $this->statusCode !== null && $this->statusCode < 400;
    }

    /**
     * @return array<string, list<string>>|null
     */
    public function getResponseHeaders(): ?array
    {
        return $this->responseHeaders;
    }

    /**
     * @param array<string, list<string>>|null $responseHeaders
     */
    public function setResponseHeaders(?array $responseHeaders): self
    {
        $this->responseHeaders = $responseHeaders;

        return $this;
    }

    /**
     * @return list<array{rule: array<string, mixed>, passed: bool, actual: ?string, reason: ?string}>
     */
    public function getCheckResults(): array
    {
        return $this->checkResults ?? [];
    }

    /**
     * @param list<array{rule: array<string, mixed>, passed: bool, actual: ?string, reason: ?string}> $checkResults
     */
    public function setCheckResults(array $checkResults): self
    {
        $this->checkResults = $checkResults === [] ? null : $checkResults;

        return $this;
    }

    public function getFailedChecks(): int
    {
        return count(array_filter($this->getCheckResults(), static fn (array $result): bool => !$result['passed']));
    }

    public function __toString(): string
    {
        return sprintf(
            '%s => %s -> %s',
            $this->source->__toString(),
            $this->uuid,
            DateTimeFormatter::format($this->updatedAt)
        );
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

    public function getSourceGroupSnapshot(): ?SourceGroupSnapshot
    {
        return $this->sourceGroupSnapshot;
    }

    public function setSourceGroupSnapshot(?SourceGroupSnapshot $sourceGroupSnapshot): self
    {
        $this->sourceGroupSnapshot = $sourceGroupSnapshot;

        return $this;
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
