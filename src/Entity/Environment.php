<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EnvironmentRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An environment (dev, staging, prod): variables that sources use as {{name}} in
 * their URL, headers, cookies, query, body and options, and journeys in their
 * values, see App\Environment\EnvironmentResolver. Secrets are variables too,
 * sealed in the database (type encrypted_text) and never shown, returned by the
 * API or the MCP server, nor sent to an AI.
 *
 * It belongs to the user who creates it and may be shared with an organization,
 * a group of it, or both (a group always lies in its organization): the same
 * access as a collection, see App\Security\CaptureAccessFilter. Any collection
 * can use an environment its user sees; a collection's default one is chosen on it.
 */
#[ORM\Entity(repositoryClass: EnvironmentRepository::class)]
#[ORM\Table(name: 'environment')]
#[ORM\HasLifecycleCallbacks]
class Environment implements \Stringable
{
  use HasUuid;

  /** A variable name: letters, digits, _, - and dots, a letter or _ first; also the HTML pattern of the form, so \- escaped as its v flag requires. */
  public const string NAME_PATTERN = '[A-Za-z_][A-Za-z0-9_.\-]{0,63}';
  public const int MAX_VARIABLES = 50;
  public const int MAX_VALUE_LENGTH = 4000;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 50)]
  #[Assert\NotBlank]
  #[Assert\Length(max: 50)]
  private ?string $name = null;

  /** Who created it; it keeps access whatever it is shared with. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?User $owner = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Organization $organization = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Team $team = null;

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
    $this->initializeUuid();
    $this->createdAt = new \DateTimeImmutable();
    $this->updatedAt = $this->createdAt;
  }

  #[ORM\PreUpdate]
  public function touch(): void
  {
    $this->updatedAt = new \DateTimeImmutable();
  }

  /** Its name and who shares it, as two environments may be named alike. */
  public function __toString(): string
  {
    $scope = array_filter([$this->organization?->getName(), $this->team?->getName()]);

    return $scope === [] ? (string) $this->name : sprintf('%s (%s)', $this->name, implode(' · ', $scope));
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
    $this->name = $name === null ? null : trim($name);

    return $this;
  }

  /** The rule of collections: its owner; an organization's participants; a group's members and its organization's owner; application administrators for both. */
  public function isSharedWith(?User $user): bool
  {
    if ($user === null) {
      return false;
    }
    if ($this->owner === $user) {
      return true;
    }
    if ($this->organization === null) {
      return false;
    }
    if ($user->isAdministrator() || $this->organization->isManagedBy($user)) {
      return true;
    }

    return $this->team !== null ? $this->team->getMembers()->contains($user) : $this->organization->hasParticipant($user);
  }

  public function getOwner(): ?User
  {
    return $this->owner;
  }

  public function setOwner(?User $owner): self
  {
    $this->owner = $owner;

    return $this;
  }

  public function getOrganization(): ?Organization
  {
    return $this->organization;
  }

  /** Another organization leaves the group, which belongs to the former one. */
  public function setOrganization(?Organization $organization): self
  {
    $this->organization = $organization;
    if ($this->team !== null && $this->team->getOrganization() !== $organization) {
      $this->team = null;
    }

    return $this;
  }

  public function getTeam(): ?Team
  {
    return $this->team;
  }

  /** A group brings its organization. */
  public function setTeam(?Team $team): self
  {
    $this->team = $team;
    if ($team !== null) {
      $this->organization = $team->getOrganization();
    }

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
