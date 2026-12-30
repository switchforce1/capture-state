<?php

declare(strict_types=1);

namespace App\Entity;

use App\Http\UrlBlocklist;
use App\Validator\ValidUrlRule;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * An address sources may not use, see App\Http\UrlBlocklist: for everyone (no organization), an
 * organization, or one of its groups. UrlRuleRepository reads the table for the checks.
 */
#[ORM\Entity]
#[ORM\Table(name: 'url_rule')]
#[ValidUrlRule]
class UrlRule
{
  use HasUuid;

  #[ORM\Id]
  #[ORM\GeneratedValue(strategy: 'IDENTITY')]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?Organization $organization = null;

  /** One group of its organization, null for all of it. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'CASCADE')]
  private ?Team $team = null;

  #[ORM\Column(length: 10)]
  private string $kind = UrlBlocklist::DOMAIN;

  /** Normalized by ValidUrlRule. */
  #[ORM\Column(length: UrlBlocklist::MAX_LENGTH)]
  private string $value = '';

  #[ORM\Column(length: 255, nullable: true)]
  #[Assert\Length(max: 255)]
  private ?string $reason = null;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?User $createdBy = null;

  #[ORM\Column]
  private \DateTimeImmutable $createdAt;

  public function __construct()
  {
    $this->initializeUuid();
    $this->createdAt = new \DateTimeImmutable();
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getOrganization(): ?Organization
  {
    return $this->organization;
  }

  public function getTeam(): ?Team
  {
    return $this->team;
  }

  /** Null for everyone. */
  public function applyTo(Organization|Team|null $target): self
  {
    $this->team = $target instanceof Team ? $target : null;
    $this->organization = $target instanceof Team ? $target->getOrganization() : $target;

    return $this;
  }

  /** Those of the application by its administrators, an organization's and its groups' by its owner too. */
  public function isManagedBy(User $user): bool
  {
    return $user->isAdministrator() || $this->organization?->isManagedBy($user) === true;
  }

  public function getKind(): string
  {
    return $this->kind;
  }

  public function setKind(?string $kind): self
  {
    $this->kind = (string) $kind;

    return $this;
  }

  public function getValue(): string
  {
    return $this->value;
  }

  public function setValue(?string $value): self
  {
    $this->value = (string) $value;

    return $this;
  }

  public function getReason(): ?string
  {
    return $this->reason;
  }

  public function setReason(?string $reason): self
  {
    $this->reason = $reason === null || trim($reason) === '' ? null : trim($reason);

    return $this;
  }

  public function getCreatedBy(): ?User
  {
    return $this->createdBy;
  }

  public function setCreatedBy(?User $user): self
  {
    $this->createdBy = $user;

    return $this;
  }

  public function getCreatedAt(): \DateTimeImmutable
  {
    return $this->createdAt;
  }

  public function __toString(): string
  {
    return $this->value;
  }
}
