<?php

namespace App\Entity;

use App\Check\JsonSchemaChecker;
use App\Doctrine\EncryptedTextType;
use App\Permission\Restrictable;
use App\Repository\SourceRepository;
use App\Validator\AllowedUrl;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity(repositoryClass: SourceRepository::class)]
#[ORM\AssociationOverrides([
  new ORM\AssociationOverride(name: 'visibilityTeams', joinTable: new ORM\JoinTable(name: 'source_visibility_team'), joinColumns: [new ORM\JoinColumn(name: 'source_id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]),
  new ORM\AssociationOverride(name: 'editingTeams', joinTable: new ORM\JoinTable(name: 'source_editing_team'), joinColumns: [new ORM\JoinColumn(name: 'source_id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]),
])]
#[AllowedUrl]
class Source implements Restrictable
{
    use HasComparisonRules;
    use HasPermissions;
    use HasUuid;

    private const METHOD_GET = 'GET';
    private const METHOD_POST = 'GET';
    private const METHOD_PUT = 'GET';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\Column(type: 'string', length: 255)]
    private $label;

    #[ORM\Column(type: 'string', length: 255)]
    private $typeCode;

    #[ORM\Column(type: 'string', length: 255)]
    private $url;

    #[ORM\OneToMany(mappedBy: 'source', targetEntity: Comparison::class, orphanRemoval: true)]
    private $comparisons;

    #[ORM\ManyToMany(targetEntity: Tag::class, inversedBy: 'sources')]
    private $tags;

    #[ORM\ManyToOne(targetEntity: SourceGroup::class, inversedBy: 'sources')]
    #[ORM\JoinColumn(nullable: false)]
    private $sourceGroup;

    /** A folder of its collection, or null at its root, see SourceFolder. */
    #[ORM\ManyToOne(inversedBy: 'sources')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?SourceFolder $folder = null;

    #[ORM\Column(type: 'string', length: 10, nullable: true)]
    private $method = self::METHOD_GET;

    #[ORM\Column(type: EncryptedTextType::NAME, nullable: true)]
    private ?string $headers = null;

    #[ORM\Column(type: EncryptedTextType::NAME, nullable: true)]
    private ?string $cookies = null;

    #[ORM\Column(type: EncryptedTextType::NAME, nullable: true)]
    private ?string $query = null;

    #[ORM\Column(type: EncryptedTextType::NAME, nullable: true)]
    private ?string $body = null;

    #[ORM\Column(type: EncryptedTextType::NAME, nullable: true)]
    private ?string $options = null;

    /**
     * JSON Schema of its response content, from an OpenAPI import or typed in:
     * what the verification "conforms to the JSON schema" uses when its rule
     * holds none, see App\Check\JsonSchemaChecker. Text, so it keeps its objects.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $responseSchema = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    /** Who created it; without one, it is its collection's owner's, see App\Permission\Permissions. */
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
        return $this->sourceGroup;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function markUpdated(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function __construct()
    {
        $this->initializeUuid();
        $this->initializePermissions();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->comparisons = new ArrayCollection();
        $this->typeCode = SourceType::JSON_URL->value;
        $this->tags = new ArrayCollection();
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

    public function getTypeCode(): ?string
    {
        return $this->typeCode;
    }

    /**
     * @throws \ValueError when the code is not a SourceType value
     */
    public function setTypeCode(string $typeCode): self
    {
        $this->typeCode = SourceType::from($typeCode)->value;

        return $this;
    }

    public function getType(): SourceType
    {
        return SourceType::tryFrom((string) $this->typeCode) ?? SourceType::JSON_URL;
    }

    public function getTypeLabel(): string
    {
        return $this->getType()->label();
    }

    public function getUrl()
    {
        return $this->url;
    }

    public function setUrl($url)
    {
        $this->url = $url;
        return $this;
    }

    /**
     * @return Collection<int, Comparison>
     */
    public function getComparisons(): Collection
    {
        return $this->comparisons;
    }

    public function addComparison(Comparison $comparison): self
    {
        if (!$this->comparisons->contains($comparison)) {
            $this->comparisons[] = $comparison;
            $comparison->setSource($this);
        }

        return $this;
    }

    public function removeComparison(Comparison $comparison): self
    {
        if ($this->comparisons->removeElement($comparison)) {
            // set the owning side to null (unless already changed)
            if ($comparison->getSource() === $this) {
                $comparison->setSource(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Tag>
     */
    public function getTags(): Collection
    {
        return $this->tags;
    }

    public function addTag(Tag $tag): self
    {
        if (!$this->tags->contains($tag)) {
            $this->tags[] = $tag;
        }

        return $this;
    }

    public function removeTag(Tag $tag): self
    {
        $this->tags->removeElement($tag);

        return $this;
    }

    public function getSourceGroup(): ?SourceGroup
    {
        return $this->sourceGroup;
    }

    public function setSourceGroup(?SourceGroup $sourceGroup): self
    {
        $this->sourceGroup = $sourceGroup;
        // A folder belongs to one collection.
        if ($this->folder !== null && $this->folder->getSourceGroup() !== $sourceGroup) {
            $this->setFolder(null);
        }

        return $this;
    }

    public function getFolder(): ?SourceFolder
    {
        return $this->folder;
    }

    /** A folder of its own collection only, see validateFolder(). */
    public function setFolder(?SourceFolder $folder): self
    {
        $this->folder?->detachSource($this);
        $this->folder = $folder;
        $folder?->attachSource($this);

        return $this;
    }

    #[Assert\Callback]
    public function validateFolder(ExecutionContextInterface $context): void
    {
        if ($this->folder !== null && $this->folder->getSourceGroup() !== $this->sourceGroup) {
            $context->buildViolation('folder.error.other_collection')
                ->setTranslationDomain('messages')
                ->atPath('folder')
                ->addViolation();
        }
    }

    public function getResponseSchema(): ?string
    {
        return $this->responseSchema;
    }

    public function setResponseSchema(?string $schema): self
    {
        $this->responseSchema = $schema === null || trim($schema) === '' ? null : trim($schema);

        return $this;
    }

    #[Assert\Callback]
    public function validateResponseSchema(ExecutionContextInterface $context): void
    {
        $problem = $this->responseSchema === null ? null : JsonSchemaChecker::problem($this->responseSchema);
        if ($problem !== null) {
            $context->buildViolation($problem)
                ->setTranslationDomain('messages')
                ->atPath('responseSchema')
                ->addViolation();
        }
    }

    /** Its folder's path, « API / v2 », or null at the root of its collection. */
    public function getFolderPath(): ?string
    {
        return $this->folder === null ? null : (string) $this->folder;
    }

    public function __toString(): string
    {
        return $this->getLabel();
    }

    public function getMethod(): ?string
    {
        return $this->method;
    }

    public function setMethod(string $method): self
    {
        $this->method = $method;

        return $this;
    }

    public function getHeaders(): ?string
    {
        return $this->headers;
    }

    public function setHeaders(?string $headers): self
    {
        $this->headers = $headers;

        return $this;
    }

    /**
     * @return list<array{key: string, value: string}>
     */
    public function getHeaderEntries(): array
    {
        if ($this->headers === null || trim($this->headers) === '') {
            return [];
        }

        $headers = json_decode($this->headers, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($headers) || array_is_list($headers)) {
            throw new \UnexpectedValueException('Source headers must contain a JSON object.');
        }

        return array_map(
            static fn (string $key, mixed $value): array => [
                'key' => $key,
                'value' => (string) $value,
            ],
            array_keys($headers),
            array_values($headers),
        );
    }

    /**
     * @param list<array{key?: string, value?: mixed}>|null $entries
     */
    public function setHeaderEntries(?array $entries): self
    {
        $headers = [];
        foreach ($entries ?? [] as $entry) {
            $key = trim((string) ($entry['key'] ?? ''));
            if ($key !== '') {
                $headers[$key] = (string) ($entry['value'] ?? '');
            }
        }

        $this->headers = $headers === []
            ? null
            : json_encode($headers, JSON_THROW_ON_ERROR);

        return $this;
    }

    public function getCookies(): ?string
    {
        return $this->cookies;
    }

    public function setCookies(?string $cookies): self
    {
        $this->cookies = $cookies;

        return $this;
    }

    public function getQuery(): ?string
    {
        return $this->query;
    }

    public function setQuery(?string $query): self
    {
        $this->query = $query;

        return $this;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function setBody(?string $body): self
    {
        $this->body = $body;

        return $this;
    }

    public function getOptions(): ?string
    {
        return $this->options;
    }

    public function setOptions(?string $options): self
    {
        $this->options = $options;

        return $this;
    }
}
