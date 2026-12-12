<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OrganizationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrganizationRepository::class)]
class Organization
{
  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  /** @var Collection<int, User> */
  #[ORM\ManyToMany(targetEntity: User::class)]
  #[ORM\JoinTable(name: 'organization_member')]
  #[ORM\JoinColumn(name: 'organization_id', onDelete: 'CASCADE')]
  #[ORM\InverseJoinColumn(name: 'user_id', onDelete: 'CASCADE')]
  private Collection $members;

  /** @var Collection<int, Team> */
  #[ORM\OneToMany(mappedBy: 'organization', targetEntity: Team::class)]
  #[ORM\OrderBy(['name' => 'ASC'])]
  private Collection $teams;

  /** @var Collection<int, SourceGroup> */
  #[ORM\OneToMany(mappedBy: 'organization', targetEntity: SourceGroup::class)]
  #[ORM\OrderBy(['name' => 'ASC'])]
  private Collection $sourceGroups;

  public function __construct(
    #[ORM\Column(length: 255)]
    private string $name,
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $owner,
  ) {
    $this->members = new ArrayCollection();
    $this->teams = new ArrayCollection();
    $this->sourceGroups = new ArrayCollection();
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getName(): string
  {
    return $this->name;
  }

  public function setName(string $name): void
  {
    $this->name = $name;
  }

  public function getOwner(): User
  {
    return $this->owner;
  }

  /** @return Collection<int, User> */
  public function getMembers(): Collection
  {
    return $this->members;
  }

  /** @return Collection<int, Team> */
  public function getTeams(): Collection
  {
    return $this->teams;
  }

  /** @return Collection<int, SourceGroup> Every collection shared with the organization or one of its teams. */
  public function getSourceGroups(): Collection
  {
    return $this->sourceGroups;
  }

  public function isManagedBy(User $user): bool
  {
    return $this->owner === $user;
  }

  /** The owner, a direct member, or a member of one of its teams. */
  public function hasParticipant(User $user): bool
  {
    if ($this->isManagedBy($user) || $this->members->contains($user)) {
      return true;
    }

    return $this->teams->exists(static fn (int $key, Team $team): bool => $team->getMembers()->contains($user));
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
