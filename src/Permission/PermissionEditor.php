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
 * organization:<id> or team:<id>. Only an offered choice, or the current one, is accepted.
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

  /** @return array<string, array{scope: string, name: ?string}> by choice, the current one included */
  public function visibilityChoices(User $user, Restrictable $element): array
  {
    if (!$element instanceof SourceGroup) {
      return $this->restrictions($user, $element, $element->getVisibility(), $element->getVisibilityTeam());
    }
    $choices = [self::visibilityOf($element) => ['scope' => $element->getVisibility(), 'name' => $element->getTeamName() ?? $element->getOrganizationName()]];
    $own = $element->getOwner() === $user;
    if ($own) {
      $choices[Scope::PRIVATE] = ['scope' => Scope::PRIVATE, 'name' => null];
    }
    // Its owner shares it with any of their organizations; who administers its organization, within it.
    $organizations = $own ? $this->organizationsOf($user) : array_filter([$element->getOrganization()]);
    foreach ($organizations as $organization) {
      $choices['organization:'.$organization->getId()] = ['scope' => Scope::ORGANIZATION, 'name' => $organization->getName()];
      foreach ($this->teams($user, $organization, $own) as $team) {
        $choices['team:'.$team->getId()] = ['scope' => Scope::TEAM, 'name' => $organization->getName().' · '.$team->getName()];
      }
    }

    return $choices;
  }

  /** @return array<string, array{scope: string, name: ?string}> */
  public function editingChoices(User $user, Restrictable $element): array
  {
    return $this->restrictions($user, $element, $element->getEditing(), $element->getEditingTeam());
  }

  public static function visibilityOf(Restrictable $element): string
  {
    return $element->getVisibility() === Scope::ORGANIZATION
      ? 'organization:'.$element->getPermissionCollection()?->getOrganization()?->getId()
      : self::choice($element->getVisibility(), $element->getVisibilityTeam());
  }

  public static function editingOf(Restrictable $element): string
  {
    return self::choice($element->getEditing(), $element->getEditingTeam());
  }

  /** @throws UserRuntimeException when a choice is not offered to the user */
  public function change(User $user, Restrictable $element, string $visibility, string $editing): bool
  {
    if (!isset($this->visibilityChoices($user, $element)[$visibility]) || !isset($this->editingChoices($user, $element)[$editing])) {
      throw new UserRuntimeException('permission.error.unavailable');
    }
    $changed = array_values(array_filter([
      $visibility === self::visibilityOf($element) ? null : 'visibility',
      $editing === self::editingOf($element) ? null : 'editing',
    ]));
    if ($changed === []) {
      return false;
    }
    // Read before: making it private takes it out of its organization's log.
    $organization = $element->getPermissionCollection()?->getOrganization();
    $wasPrivate = Permissions::visibility($element)['scope'] === Scope::PRIVATE;
    $this->entityManager->wrapInTransaction(function () use ($element, $visibility, $editing, $changed): void {
      if (in_array('visibility', $changed, true)) {
        if ($element instanceof SourceGroup) {
          $element->shareWith($this->audience($visibility));
        } else {
          /** @var Source|Snapshot|Scenario $element */
          $element->restrictVisibility(...$this->scope($visibility));
        }
      }
      if (in_array('editing', $changed, true)) {
        $element->restrictEditing(...$this->scope($editing));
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

  /** @return array<string, array{scope: string, name: ?string}> */
  private function restrictions(User $user, Restrictable $element, string $scope, ?Team $team): array
  {
    $own = Permissions::ownerOf($element) === $user;
    $choices = [
      Scope::INHERIT => ['scope' => Scope::INHERIT, 'name' => null],
      self::choice($scope, $team) => ['scope' => $scope, 'name' => $team?->getName()],
    ];
    $collection = $element->getPermissionCollection();
    // Within a collection shared with its whole organization: a group is already the narrowest audience.
    if ($collection?->getOrganization() !== null && $collection->getTeam() === null) {
      foreach ($this->teams($user, $collection->getOrganization(), $own) as $offered) {
        $choices['team:'.$offered->getId()] = ['scope' => Scope::TEAM, 'name' => $offered->getName()];
      }
    }
    // Only for oneself: anyone else would lose it.
    if ($own) {
      $choices[Scope::PRIVATE] = ['scope' => Scope::PRIVATE, 'name' => null];
    }

    return $choices;
  }

  /** @return list<Organization> */
  private function organizationsOf(User $user): array
  {
    $repository = $this->entityManager->getRepository(Organization::class);
    \assert($repository instanceof OrganizationRepository);

    return $repository->restrictToParticipant($repository->createQueryBuilder('organization'), $user)
      ->orderBy('organization.name')->getQuery()->getResult();
  }

  /**
   * The groups the user may name: those they belong to, and all of them when they administer the
   * organization, provided they keep access to the element.
   *
   * @return list<Team>
   */
  private function teams(User $user, Organization $organization, bool $own): array
  {
    $all = $organization->isManagedBy($user) || ($own && $this->roles->isAdmin($user, $organization));
    $teams = array_values(array_filter(
      $organization->getTeams()->toArray(),
      static fn (Team $team): bool => $all || $team->getMembers()->contains($user),
    ));
    usort($teams, static fn (Team $a, Team $b): int => strnatcasecmp($a->getName(), $b->getName()));

    return $teams;
  }

  private static function choice(string $scope, ?Team $team): string
  {
    return $scope === Scope::TEAM ? 'team:'.$team?->getId() : $scope;
  }

  /** @return array{string, ?Team} */
  private function scope(string $choice): array
  {
    $audience = $this->audience($choice);

    return $audience instanceof Team ? [Scope::TEAM, $audience] : [$choice, null];
  }

  private function audience(string $choice): Organization|Team|null
  {
    [$scope, $id] = explode(':', $choice, 2) + [1 => null];

    return match ($scope) {
      Scope::ORGANIZATION => $this->entityManager->find(Organization::class, (int) $id),
      Scope::TEAM => $this->entityManager->find(Team::class, (int) $id),
      default => null,
    } ?? (in_array($scope, [Scope::PRIVATE, Scope::INHERIT], true) ? null : throw new UserRuntimeException('permission.error.unavailable'));
  }
}
