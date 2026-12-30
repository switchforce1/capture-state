<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Team
{
  use HasUuid;

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  /** @var Collection<int, User> */
  #[ORM\ManyToMany(targetEntity: User::class)]
  #[ORM\JoinTable(name: 'team_member')]
  #[ORM\JoinColumn(name: 'team_id', onDelete: 'CASCADE')]
  #[ORM\InverseJoinColumn(name: 'user_id', onDelete: 'CASCADE')]
  private Collection $members;

  public function __construct(
    #[ORM\Column(length: 255)]
    private string $name,
    #[ORM\ManyToOne(inversedBy: 'teams')]
    #[ORM\JoinColumn(nullable: false)]
    private Organization $organization,
  ) {
    $this->initializeUuid();
    $this->members = new ArrayCollection();
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getName(): string
  {
    return $this->name;
  }

  public function getOrganization(): Organization
  {
    return $this->organization;
  }

  /** @return Collection<int, User> */
  public function getMembers(): Collection
  {
    return $this->members;
  }

  public function addMember(User $user): void
  {
    if (!$this->members->contains($user)) {
      $this->members->add($user);
    }
  }

  public function removeMember(User $user): void
  {
    $this->members->removeElement($user);
  }
}
