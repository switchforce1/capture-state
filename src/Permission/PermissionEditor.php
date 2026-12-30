<?php

declare(strict_types=1);

namespace App\Permission;

use App\Audit\AuditLog;
use App\Entity\Organization;
use App\Entity\Scenario;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Organization\OrganizationRoles;
use App\Repository\OrganizationRepository;
use App\Translation\UserRuntimeException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The choices of the permissions page and what they change. A choice is a text: inherit, private,
 * organization:<id> or team:<id>; several groups of one organization go together, the others stand
 * alone. Only offered choices, or the current ones, are accepted, and only people who see may edit.
 */
final class PermissionEditor
{
  /** The elements with permissions, by the name in their page's address. */
  public const array TYPES = [
    'collection' => SourceGroup::class,
    'source' => Source::class,
    'capture' => Snapshot::class,
    'scenario' => Scenario::class,
  ];

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly OrganizationRoles $roles,
    private readonly AuditLog $audit,
  ) {
  }

  /** @return array<string, array{scope: string, name: ?string, organization: ?string}> by choice, the current ones included */
  public function visibilityChoices(User $user, Restrictable $element): array
  {
    if (!$element instanceof SourceGroup) {
      return $this->restrictions($user, $element, $element->getVisibility(), $element->getVisibilityTeams());
    }
    $own = $element->getOwner() === $user;
    $current = $element->getOrganization();
    $choices = $own || $current === null ? [Scope::PRIVATE => self::offer(Scope::PRIVATE)] : [];
    // Its owner shares it with any of their organizations; who administers its organization, within it.
    $organizations = $own ? $this->organizationsOf($user) : [];
    if ($current !== null && !in_array($current, $organizations, true)) {
      $organizations[] = $current;
    }
    foreach ($organizations as $organization) {
      // Its owner, once a mere member, keeps the current sharing or narrows it, and does not open it again.
      if ($this->administers($user, $organization) || $element->getVisibility() === Scope::ORGANIZATION) {
        $choices['organization:'.$organization->getUuid()] = self::offer(Scope::ORGANIZATION, $organization->getName(), $organization);
      }
      $choices += self::offerTeams([...$this->teams($user, $organization, $own), ...($organization === $current ? $element->getTeams() : [])]);
    }

    return $choices;
  }

  /** @return array<string, array{scope: string, name: ?string, organization: ?string}> */
  public function editingChoices(User $user, Restrictable $element): array
  {
    if ($element instanceof SourceGroup) {
      // The same choices, plus its own once it no longer matches them.
      return $this->visibilityChoices($user, $element)
        + ($element->getEditing() === Scope::PRIVATE ? [Scope::PRIVATE => self::offer(Scope::PRIVATE)] : [])
        + self::offerTeams($element->getEditingTeams());
    }

    return $this->restrictions($user, $element, $element->getEditing(), $element->getEditingTeams());
  }

  /** @return list<string> the current choices */
  public static function visibilityOf(Restrictable $element): array
  {
    return $element->getVisibility() === Scope::ORGANIZATION
      ? ['organization:'.$element->getPermissionCollection()?->getOrganization()?->getUuid()]
      : self::chosen($element->getVisibility(), $element->getVisibilityTeams());
  }

  /** @return list<string> a collection edited by everyone who sees it has the choices of its visibility */
  public static function editingOf(Restrictable $element): array
  {
    if ($element instanceof SourceGroup && $element->getEditing() === Scope::INHERIT) {
      return self::visibilityOf($element);
    }

    return self::chosen($element->getEditing(), $element->getEditingTeams());
  }

  /**
   * @param list<string> $visibility choices
   * @param list<string> $editing
   *
   * @throws UserRuntimeException when a choice is not offered to the user, or not with the others
   */
  public function change(User $user, Restrictable $element, array $visibility, array $editing): bool
  {
    [$seenBy, $visibilityTeams] = $this->audience($visibility, $this->visibilityChoices($user, $element));
    [$editedBy, $editingTeams] = $this->audience($editing, $this->editingChoices($user, $element));
    if ($element instanceof SourceGroup && $this->followsVisibility($element, $visibility, $editing, $seenBy)) {
      [$editedBy, $editingTeams] = [Scope::INHERIT, []];
    } elseif (!self::isWithin($editing, $visibility, $seenBy, $editingTeams)) {
      throw new UserRuntimeException('permission.error.wider');
    }
    $changed = array_values(array_filter([
      self::same($visibility, self::visibilityOf($element)) ? null : 'visibility',
      $editedBy === $element->getEditing() && self::same(self::chosen($editedBy, $editingTeams), self::chosen($editedBy, $element->getEditingTeams())) ? null : 'editing',
    ]));
    if ($changed === []) {
      return false;
    }
    // Read before: making it private takes it out of its organization's log.
    $organization = $element->getPermissionCollection()?->getOrganization();
    $wasPrivate = Permissions::visibility($element)['scope'] === Scope::PRIVATE;
    $this->entityManager->wrapInTransaction(function () use ($element, $seenBy, $visibilityTeams, $editedBy, $editingTeams, $changed): void {
      if (in_array('visibility', $changed, true)) {
        if ($element instanceof SourceGroup) {
          $element->shareWith($seenBy instanceof Organization ? $seenBy : ($visibilityTeams[0] ?? null)?->getOrganization(), ...$visibilityTeams);
        } else {
          /** @var Source|Snapshot|Scenario $element */
          $element->restrictVisibility($seenBy, ...$visibilityTeams);
        }
      }
      if (in_array('editing', $changed, true)) {
        $element->restrictEditing($editedBy, ...$editingTeams);
      }
      $this->entityManager->flush();
      if ($element instanceof Snapshot && $element->getVisibility() !== Scope::INHERIT) {
        $this->releasePayload($this->entityManager->getConnection(), (int) $element->getId());
      }
    });
    $private = $wasPrivate || (Permissions::visibility($element)['scope'] === Scope::PRIVATE && !$element instanceof SourceGroup);
    $this->audit->record(
      AuditLog::PERMISSIONS_CHANGED,
      (string) array_search($this->entityManager->getClassMetadata($element::class)->getName(), self::TYPES, true),
      $element->getId(),
      (string) $element,
      // The log of an organization does not name what its administrators cannot see.
      $private ? null : $organization,
      ['permissions' => $changed],
    );

    return true;
  }

  /**
   * Whether everyone who sees the collection edits it: the same choices, or the ones it had, left as they
   * were while the visibility changed under them. Kept to its owner on purpose, it stays so once shared.
   *
   * @param list<string> $visibility
   * @param list<string> $editing
   */
  private function followsVisibility(SourceGroup $element, array $visibility, array $editing, string|Organization $seenBy): bool
  {
    if (self::same($editing, $visibility)) {
      return !($editing === [Scope::PRIVATE] && $element->getEditing() === Scope::PRIVATE);
    }

    return $element->getEditing() === Scope::INHERIT
      && self::same($editing, self::editingOf($element))
      && !self::isWithin($editing, $visibility, $seenBy, $element->getTeams());
  }

  /**
   * Whether those who edit are among those who see.
   *
   * @param list<string> $editing
   * @param list<string> $visibility
   * @param list<Team>   $editingTeams
   */
  private static function isWithin(array $editing, array $visibility, string|Organization $seenBy, array $editingTeams): bool
  {
    if ($editing === [Scope::PRIVATE] || $editing === [Scope::INHERIT] || array_diff($editing, $visibility) === []) {
      return true;
    }
    if ($editingTeams === []) {
      return false;
    }

    // Inherited, the offered groups are already those of the collection.
    return $seenBy === Scope::INHERIT || ($seenBy instanceof Organization && $editingTeams[0]->getOrganization() === $seenBy);
  }

  /**
   * Captures with the same content share the first one's (Snapshot::sharePayloadOf()). Once restricted, a
   * capture holds no content for others, who could not read it any more: each restricted one gets its
   * own copy, the others share that of the first of them.
   */
  private function releasePayload(Connection $db, int $id): void
  {
    $sharing = $db->fetchAllKeyValue('SELECT id, visibility FROM snapshot WHERE payload_snapshot_id = ? ORDER BY id FOR UPDATE', [$id]);
    if ($sharing === []) {
      return;
    }
    $open = array_keys($sharing, Scope::INHERIT, true);
    $holder = $open[0] ?? null;
    $copies = [...array_diff(array_keys($sharing), $open), ...($holder === null ? [] : [$holder])];
    $db->executeStatement(
      'UPDATE snapshot SET raw_data = held.raw_data, data = held.data, payload_snapshot_id = NULL FROM snapshot held WHERE held.id = ? AND snapshot.id IN (?)',
      [$id, $copies],
      [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER],
    );
    if ($holder !== null) {
      $db->executeStatement('UPDATE snapshot SET payload_snapshot_id = ? WHERE payload_snapshot_id = ?', [$holder, $id]);
    }
  }

  /**
   * @param list<Team> $current
   *
   * @return array<string, array{scope: string, name: ?string, organization: ?string}>
   */
  private function restrictions(User $user, Restrictable $element, string $scope, array $current): array
  {
    $own = Permissions::ownerOf($element) === $user;
    $choices = [Scope::INHERIT => self::offer(Scope::INHERIT)];
    // Only for oneself: anyone else would lose it.
    if ($own || in_array(Scope::PRIVATE, self::chosen($scope, $current), true)) {
      $choices[Scope::PRIVATE] = self::offer(Scope::PRIVATE);
    }
    $collection = $element->getPermissionCollection();
    $offered = $collection?->getOrganization() === null ? [] : $this->teams($user, $collection->getOrganization(), $own);
    // Shared with some groups, the collection narrows to fewer of them; a single one is already the narrowest.
    $shared = $collection?->getTeams() ?? [];
    if ($shared !== []) {
      $offered = count($shared) === 1 ? [] : array_values(array_filter($offered, static fn (Team $team): bool => in_array($team, $shared, true)));
    }

    return $choices + self::offerTeams([...$offered, ...$current]);
  }

  /** @return list<Organization> those they own or administer, all of them for an application administrator */
  private function organizationsOf(User $user): array
  {
    $repository = $this->entityManager->getRepository(Organization::class);
    \assert($repository instanceof OrganizationRepository);

    return array_values(array_filter(
      $repository->offeredTo($repository->createQueryBuilder('organization'), $user)
        ->orderBy('organization.name')->getQuery()->getResult(),
      fn (Organization $organization): bool => $this->administers($user, $organization),
    ));
  }

  /**
   * The groups the user may name: all of them for the owner of the organization; for its administrators,
   * all of them on their own elements, and those they belong to on the others, which they keep seeing.
   * No one else names any.
   *
   * @return list<Team>
   */
  private function teams(User $user, Organization $organization, bool $own): array
  {
    if (!$this->administers($user, $organization)) {
      return [];
    }
    $all = $own || $organization->isManagedBy($user);
    $teams = array_values(array_filter(
      $organization->getTeams()->toArray(),
      static fn (Team $team): bool => $all || $team->getMembers()->contains($user),
    ));
    usort($teams, static fn (Team $a, Team $b): int => strnatcasecmp($a->getName(), $b->getName()));

    return $teams;
  }

  private function administers(User $user, Organization $organization): bool
  {
    return $this->roles->manages($user, $organization);
  }

  /** @return array{scope: string, name: ?string, organization: ?string} */
  private static function offer(string $scope, ?string $name = null, ?Organization $organization = null): array
  {
    return ['scope' => $scope, 'name' => $name, 'organization' => $organization?->getName()];
  }

  /**
   * @param list<Team> $teams
   *
   * @return array<string, array{scope: string, name: ?string, organization: ?string}>
   */
  private static function offerTeams(array $teams): array
  {
    $choices = [];
    foreach ($teams as $team) {
      $choices['team:'.$team->getUuid()] = self::offer(Scope::TEAM, $team->getName(), $team->getOrganization());
    }

    return $choices;
  }

  /**
   * @param list<Team> $teams
   *
   * @return list<string>
   */
  private static function chosen(string $scope, array $teams): array
  {
    // Its groups deleted, it is left to its owner.
    return $scope !== Scope::TEAM ? [$scope] : ($teams === [] ? [Scope::PRIVATE] : array_map(static fn (Team $team): string => 'team:'.$team->getUuid(), $teams));
  }

  /**
   * @param list<string> $first
   * @param list<string> $second
   */
  private static function same(array $first, array $second): bool
  {
    return array_diff($first, $second) === [] && array_diff($second, $first) === [];
  }

  /**
   * @param list<string>         $chosen
   * @param array<string, mixed> $offered
   *
   * @return array{string|Organization, list<Team>} an organization, or a scope and its groups
   */
  private function audience(array $chosen, array $offered): array
  {
    if ($chosen === []) {
      throw new UserRuntimeException('permission.error.empty');
    }
    $teams = [];
    $alone = null;
    foreach (array_unique($chosen) as $choice) {
      if (!isset($offered[$choice])) {
        throw new UserRuntimeException('permission.error.unavailable');
      }
      [$scope, $uuid] = explode(':', $choice, 2) + [1 => null];
      $found = match ($scope) {
        Scope::ORGANIZATION => $this->entityManager->getRepository(Organization::class)->findOneBy(['uuid' => $uuid]),
        Scope::TEAM => $this->entityManager->getRepository(Team::class)->findOneBy(['uuid' => $uuid]),
        default => $scope,
      } ?? throw new UserRuntimeException('permission.error.unavailable');
      if ($found instanceof Team) {
        $teams[] = $found;
      } elseif ($alone !== null) {
        throw new UserRuntimeException('permission.error.combination');
      } else {
        $alone = $found;
      }
    }
    $organizations = array_unique(array_map(static fn (Team $team): ?int => $team->getOrganization()->getId(), $teams));
    if (($alone !== null && $teams !== []) || count($organizations) > 1) {
      throw new UserRuntimeException('permission.error.combination');
    }

    return [$alone ?? Scope::TEAM, $teams];
  }
}
