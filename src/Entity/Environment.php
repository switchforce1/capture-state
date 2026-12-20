<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EnvironmentRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An environment of a collection (dev, staging, prod): variables its sources use
 * as {{name}} in their URL, headers, cookies, query, body and options, and in
 * their journeys, see App\Environment\EnvironmentResolver. Secrets are variables
 * too, sealed in the database (type encrypted_text) and never shown, returned by
 * the API or the MCP server, nor sent to an AI. The first environment of a
 * collection, by position, is used when none is chosen.
 */
#[ORM\Entity(repositoryClass: EnvironmentRepository::class)]
#[ORM\Table(name: 'environment')]
#[ORM\UniqueConstraint(name: 'environment_group_name', columns: ['source_group_id', 'name'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['sourceGroup', 'name'], message: 'environment.error.name_taken', errorPath: 'name')]
class Environment implements \Stringable
{
  /** A variable name: letters, digits, _, - and dots, a letter or _ first. */
  public const string NAME_PATTERN = '[A-Za-z_][A-Za-z0-9_.-]{0,63}';
  public const int MAX_VARIABLES = 50;
  public const int MAX_VALUE_LENGTH = 4000;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\ManyToOne(inversedBy: 'environments')]
  #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
  #[Assert\NotNull(message: 'environment.error.collection_required')]
  private ?SourceGroup $sourceGroup = null;

  #[ORM\Column(length: 50)]
  #[Assert\NotBlank]
  #[Assert\Length(max: 50)]
  private ?string $name = null;

  /** Order in the collection; the first one is used by default. */
  #[ORM\Column(type: 'smallint', options: ['default' => 0])]
  #[Assert\Range(min: 0, max: 999)]
  private int $position = 0;

  /** @var array<string, string>|null plain variables, name => value */
  #[ORM\Column(type: 'json', nullable: true)]
  private ?array $variables = null;

  /** JSON object of the secret variables, name => value, sealed by EncryptedTextType. */
  #[ORM\Column(type: 'encrypted_text', nullable: true)]
  private ?string $secrets = null;

  #[ORM\Column]
  private \DateTimeImmutable $createdAt;

  #[ORM\Column]
  private \DateTimeImmutable $updatedAt;

  /** Form only: a variable that cannot be saved, and why. */
  private ?string $entriesError = null;

  public function __construct()
  {
    $this->createdAt = new \DateTimeImmutable();
    $this->updatedAt = $this->createdAt;
  }

  #[ORM\PreUpdate]
  public function touch(): void
  {
    $this->updatedAt = new \DateTimeImmutable();
  }

  public function __toString(): string
  {
    return sprintf('%s · %s', $this->sourceGroup?->getName() ?? '?', $this->name ?? '');
  }

  public function getId(): ?int
  {
    return $this->id;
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

  public function getName(): ?string
  {
    return $this->name;
  }

  public function setName(?string $name): self
  {
    $this->name = $name === null ? null : trim($name);

    return $this;
  }

  public function getPosition(): int
  {
    return $this->position;
  }

  public function setPosition(?int $position): self
  {
    $this->position = $position ?? 0;

    return $this;
  }

  /** @return array<string, string> */
  public function getVariables(): array
  {
    return $this->variables ?? [];
  }

  /** @param array<string, string> $variables */
  public function setVariables(array $variables): self
  {
    $this->variables = $variables === [] ? null : $variables;

    return $this;
  }

  /** @return array<string, string> the secret values, clear: never display or send them */
  public function getSecrets(): array
  {
    if ($this->secrets === null || $this->secrets === '') {
      return [];
    }
    $secrets = json_decode($this->secrets, true);

    return is_array($secrets) ? array_map('strval', $secrets) : [];
  }

  /** @param array<string, string> $secrets */
  public function setSecrets(array $secrets): self
  {
    $secrets = array_map('strval', $secrets);
    // Written only when they change: a sealed value differs at each write.
    if ($secrets !== $this->getSecrets()) {
      $this->secrets = $secrets === [] ? null : json_encode($secrets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    return $this;
  }

  /** @return list<string> */
  public function getSecretNames(): array
  {
    return array_keys($this->getSecrets());
  }

  /** @return array<string, string> every variable, the secrets included, as the sources use them */
  public function values(): array
  {
    return $this->getSecrets() + $this->getVariables();
  }

  /**
   * The variables as the form lists them: secrets without their value.
   *
   * @return list<array{name: string, value: string, secret: bool}>
   */
  public function getVariableEntries(): array
  {
    $entries = [];
    foreach ($this->getVariables() as $name => $value) {
      $entries[] = ['name' => (string) $name, 'value' => $value, 'secret' => false];
    }
    foreach ($this->getSecretNames() as $name) {
      $entries[] = ['name' => (string) $name, 'value' => '', 'secret' => true];
    }

    return $entries;
  }

  /**
   * From the form: an empty secret keeps the value saved under its name.
   *
   * @param list<array{name?: ?string, value?: ?string, secret?: ?bool}>|null $entries
   */
  public function setVariableEntries(?array $entries): self
  {
    $this->entriesError = null;
    $saved = $this->getSecrets();
    $variables = [];
    $secrets = [];
    foreach ($entries ?? [] as $entry) {
      $name = trim((string) ($entry['name'] ?? ''));
      $value = (string) ($entry['value'] ?? '');
      if ($name === '' && $value === '') {
        continue;
      }
      if (preg_match('/^'.self::NAME_PATTERN.'$/', $name) !== 1) {
        $this->entriesError ??= 'environment.error.variable_name';
        continue;
      }
      if (isset($variables[$name]) || isset($secrets[$name])) {
        $this->entriesError ??= 'environment.error.variable_twice';
        continue;
      }
      if (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
        $this->entriesError ??= 'environment.error.variable_length';
        continue;
      }
      if ((bool) ($entry['secret'] ?? false)) {
        if ($value === '' && !isset($saved[$name])) {
          $this->entriesError ??= 'environment.error.secret_required';
          continue;
        }
        $secrets[$name] = $value === '' ? $saved[$name] : $value;
      } else {
        $variables[$name] = $value;
      }
    }
    if (count($variables) + count($secrets) > self::MAX_VARIABLES) {
      $this->entriesError ??= 'environment.error.too_many';
    }
    if ($this->entriesError === null) {
      $this->setVariables($variables);
      $this->setSecrets($secrets);
    }

    return $this;
  }

  #[Assert\Callback]
  public function validateEntries(ExecutionContextInterface $context): void
  {
    if ($this->entriesError !== null) {
      $context->buildViolation($this->entriesError)
        ->setParameters(['max' => self::MAX_VARIABLES, 'length' => self::MAX_VALUE_LENGTH])
        ->setTranslationDomain('messages')
        ->atPath('variableEntries')
        ->addViolation();
    }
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
