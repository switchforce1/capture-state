<?php

declare(strict_types=1);

namespace App\Tag;

use App\Entity\Organization;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\User;
use App\Organization\OrganizationRoles;
use App\Repository\OrganizationRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Who a tag is for, and who changes it, by who created it (Tag::$origin, kept from then on):
 * - an application administrator: for everyone, or for one organization; only application administrators change it;
 * - an administrator of its organization: only the administrators of that organization change it;
 * - a member: for one of their organizations or groups; whoever it is shared with changes it, except viewers.
 * A user without any organization keeps their tags to themselves. Only its creator changes whom it is for,
 * and only they or an administrator delete it. The same visibility is in SQL in CaptureAccessFilter and in
 * DQL in TagRepository::offeredTo(): change them together.
 */
final class TagAccess
{
  public function __construct(
    private readonly OrganizationRoles $roles,
    private readonly OrganizationRepository $organizations,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /** Whether the user may put it on a source; the filter also shows them those of the sources they see. */
  public function isSharedWith(Tag $tag, User $user): bool
  {
    return $tag->getOwner() === $user || $tag->isForEveryone() || $this->role($tag, $user) !== null;
  }

  public function canEdit(Tag $tag, User $user): bool
  {
    return match ($tag->getOrigin()) {
      Tag::BY_ADMINISTRATOR => $user->isAdministrator(),
      Tag::BY_ORGANIZATION_ADMIN => $tag->getOrganization() === null ? $tag->getOwner() === $user : $this->roles->isAdmin($user, $tag->getOrganization()),
      default => $tag->getOwner() === $user || !in_array($this->role($tag, $user), [null, OrganizationRoles::VIEWER], true),
    };
  }

  public function canDelete(Tag $tag, User $user): bool
  {
    if (!$this->canEdit($tag, $user)) {
      return false;
    }

    return $tag->getOrigin() !== Tag::BY_MEMBER || $tag->getOwner() === $user
      || ($tag->getOrganization() !== null && $this->roles->isAdmin($user, $tag->getOrganization()));
  }

  /** Whom it is for belongs to its creator, while they may change it. */
  public function canShare(Tag $tag, User $user): bool
  {
    return $tag->getOwner() === $user && $this->canEdit($tag, $user);
  }

  /** @return array<string, string> what the form offers, value (Tag::getSharing()) => label */
  public function choices(Tag $tag, User $user): array
  {
    $choices = [];
    if ($this->canShare($tag, $user)) {
      foreach ($this->targets($tag, $user) as $value => $target) {
        $choices[$value] = $this->describe($target);
      }
    }
    // The current one stays, even when its creator could not choose it any more.
    if ($tag->getId() !== null || $choices === []) {
      $choices += [$tag->getSharing() => $this->label($tag)];
    }

    return $choices;
  }

  /** @throws \InvalidArgumentException when the user is not offered it */
  public function share(Tag $tag, User $user, string $sharing): void
  {
    if ($tag->getId() !== null && $sharing === $tag->getSharing()) {
      return;
    }
    $targets = $this->canShare($tag, $user) ? $this->targets($tag, $user) : [];
    if (!array_key_exists($sharing, $targets)) {
      throw new \InvalidArgumentException('This visibility is not offered.');
    }
    $target = $targets[$sharing];
    $organization = $target instanceof Team ? $target->getOrganization() : $target;
    $tag->shareWith($target, match (true) {
      $this->byAdministrator($tag, $user) => Tag::BY_ADMINISTRATOR,
      $organization !== null && $this->roles->isAdmin($user, $organization) => Tag::BY_ORGANIZATION_ADMIN,
      default => Tag::BY_MEMBER,
    });
  }

  public function label(Tag $tag): string
  {
    return $tag->isForEveryone()
      ? $this->translator->trans('tag.everyone')
      : $this->describe($tag->getTeam() ?? $tag->getOrganization());
  }

  /** @return array<string, Organization|Team|null> null for everyone, or for its creator only */
  private function targets(Tag $tag, User $user): array
  {
    if ($this->byAdministrator($tag, $user)) {
      $targets = [Tag::EVERYONE => null];
      foreach ($this->organizations->findBy([], ['name' => 'ASC', 'id' => 'ASC']) as $organization) {
        $targets['organization:'.$organization->getUuid()] = $organization;
      }

      return $targets;
    }
    $targets = [];
    foreach ($this->organizations->participatedBy($user) as $organization) {
      // A viewer changes nothing of what they see, tags included.
      if ($this->roles->forScope($user, $organization) !== OrganizationRoles::VIEWER) {
        $targets['organization:'.$organization->getUuid()] = $organization;
      }
      $admin = $this->roles->isAdmin($user, $organization);
      foreach ($organization->getTeams() as $team) {
        if ($admin || !in_array($this->roles->forScope($user, $organization, $team), [null, OrganizationRoles::VIEWER], true)) {
          $targets['team:'.$team->getUuid()] = $team;
        }
      }
    }

    return $targets === [] ? [Tag::PRIVATE => null] : $targets;
  }

  /** A tag created before its owner became an administrator stays a member's. */
  private function byAdministrator(Tag $tag, User $user): bool
  {
    return $tag->getId() === null ? $user->isAdministrator() : $tag->getOrigin() === Tag::BY_ADMINISTRATOR;
  }

  private function role(Tag $tag, User $user): ?string
  {
    return $this->roles->forScope($user, $tag->getOrganization(), ...array_filter([$tag->getTeam()]));
  }

  private function describe(Organization|Team|null $target): string
  {
    return match (true) {
      $target instanceof Team => $this->translator->trans('tag.team', ['organization' => $target->getOrganization()->getName(), 'team' => $target->getName()]),
      $target instanceof Organization => $this->translator->trans('tag.organization', ['organization' => $target->getName()]),
      default => $this->translator->trans('tag.private'),
    };
  }
}
