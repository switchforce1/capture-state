<?php

namespace App\Entity;

use App\Formatter\DateTimeFormatter;
use App\Repository\SnapshotRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: SnapshotRepository::class)]
class Snapshot
{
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

    #[ORM\ManyToOne(targetEntity: Source::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Source $source = null;

    #[ORM\ManyToOne(targetEntity: SourceGroupSnapshot::class, inversedBy: 'snapshots')]
    #[ORM\JoinColumn(nullable: true)]
    private $sourceGroupSnapshot;

    /**
     * Snapshot constructor.
     */
    public function __construct()
    {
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
        return $this->data;
    }

    public function setData(?array $data): self
    {
        $this->data = $data;

        return $this;
    }

    public function getRawData(): ?string
    {
        return $this->rawData;
    }

    public function setRawData(string $rawData): self
    {
        $this->rawData = $rawData;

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


}
