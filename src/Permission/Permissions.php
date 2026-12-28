<?php

declare(strict_types=1);

namespace App\Permission;

use App\Entity\CaptureSchedule;
use App\Entity\ScenarioStep;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Organization\OrganizationRoles;

/**
 * Visibility and edit right of collections, sources, captures and scenarios. A source and a scenario
 * inherit from their collection, a capture from its source. An element may restrict what it inherits, to
 * some groups or to its owner, never open it: what a user may do needs every element up to the collection.
 *
 * The visibility is applied by the capture_access filter (App\Security\CaptureAccessFilter), in SQL:
 * keep passes() in step with its restriction(). An element without an owner is its collection's owner's.
 */
final class Permissions
{
  public function __construct(private readonly OrganizationRoles $roles)
  {
  }

  /** Whether the edit rights, up to the collection, let the user edit; the role is OrganizationRoles'. */
  public function allowsEditing(User $user, Restrictable $element): bool
  {
    // They see everything: what is not shared with them, they only read.
    if ($user->isAdministrator() && !$this->isSharedWith($user, $element)) {
      return false;
    }
    foreach (self::chain($element) as $link) {
      if (!$this->passes($user, $link, $link->getEditing(), $link->getEditingTeams(), editing: true)) {
        return false;
      }
    }

    return true;
  }

  /** Whether the user sees the element, by the rule of the filter, for the workers, which have none. */
  public function allowsSeeing(User $user, Restrictable $element): bool
  {
    return $user->isAdministrator() || $this->isSharedWith($user, $element);
  }

  /** Whether they see it by its sharing, not as an application administrator. */
  public function isSharedWith(User $user, Restrictable $element): bool
  {
    foreach (self::chain($element) as $link) {
      if ($link instanceof SourceGroup) {
        // Its owner, or someone it is shared with, now: they may have left the organization or the group.
        if ($this->roles->sharedRole($user, $link) === null) {
          return false;
        }
      } elseif (!$this->passes($user, $link, $link->getVisibility(), $link->getVisibilityTeams())) {
        return false;
      }
    }

    return true;
  }

  /**
   * Who changes them: the owner of the element or of its collection, and those who administer the
   * organization. The caller loaded the element through the filter: they see it.
   */
  public function canManage(User $user, Restrictable $element): bool
  {
    if ($user->isAdministrator() && !$this->isSharedWith($user, $element)) {
      return false;
    }
    $collection = $element->getPermissionCollection();
    if (self::ownerOf($element) === $user || $collection?->getOwner() === $user) {
      return true;
    }
    $organization = $collection?->getOrganization();

    return $organization !== null && $this->roles->isAdmin($user, $organization);
  }

  /** Whether a schedule's owner still sees what it captures or tests. */
  public function allowsSchedule(CaptureSchedule $schedule): bool
  {
    $owner = $schedule->getOwner();
    if ($owner === null) {
      return true;
    }
    $elements = [
      $schedule->getSourceGroup(),
      $schedule->getSource(),
      $schedule->getComparedSource(),
      $schedule->getWebJourney()?->getSource(),
      $schedule->getScenario(),
      ...array_map(
        static fn (ScenarioStep $step): ?Source => $step->getSource() ?? $step->getJourney()?->getSource(),
        $schedule->getScenario()?->getSteps()->toArray() ?? [],
      ),
    ];
    foreach (array_filter($elements) as $element) {
      if (!$this->allowsSeeing($owner, $element)) {
        return false;
      }
    }

    return true;
  }

  /** Whether some people see the collection of the source but not the source. */
  public static function isHiddenInCollection(Source $source): bool
  {
    $collection = $source->getSourceGroup();
    if ($source->getVisibility() === Scope::INHERIT || $collection === null) {
      return false;
    }

    return $collection->getVisibility() !== Scope::PRIVATE || self::ownerOf($source) !== $collection->getOwner();
  }

  public static function ownerOf(Restrictable $element): ?User
  {
    return $element->getOwner() ?? $element->getPermissionCollection()?->getOwner();
  }

  /**
   * What applies to the element, its own or what it inherits, to display it.
   *
   * @return array{scope: string, name: ?string, inherited: bool, names: list<string>} the organization, the groups or the owner
   */
  public static function visibility(Restrictable $element): array
  {
    foreach (self::chain($element) as $link) {
      // The group of an element of a collection made private since sees neither.
      if ($link->getVisibility() === Scope::TEAM && $link->getPermissionCollection()?->getVisibility() === Scope::PRIVATE) {
        continue;
      }
      if ($link->getVisibility() !== Scope::INHERIT) {
        return self::describe($link, $link->getVisibility(), $link->getVisibilityTeams(), $link !== $element);
      }
    }

    return ['scope' => Scope::PRIVATE, 'name' => null, 'inherited' => true, 'names' => []];
  }

  /** @return array{scope: string, name: ?string, inherited: bool, names: list<string>} INHERIT: everyone who sees it, as their role lets them */
  public static function editing(Restrictable $element): array
  {
    foreach (self::chain($element) as $link) {
      if ($link->getEditing() !== Scope::INHERIT) {
        return self::describe($link, $link->getEditing(), $link->getEditingTeams(), $link !== $element);
      }
    }

    return ['scope' => Scope::INHERIT, 'name' => null, 'inherited' => !$element instanceof SourceGroup, 'names' => []];
  }

  /** @return list<Restrictable> the element, then its parents up to the collection */
  private static function chain(Restrictable $element): array
  {
    $chain = [];
    for ($link = $element; $link !== null; $link = $link->getPermissionParent()) {
      $chain[] = $link;
    }

    return $chain;
  }

  /**
   * @param list<Team> $teams
   *
   * @return array{scope: string, name: ?string, inherited: bool, names: list<string>}
   */
  private static function describe(Restrictable $element, string $scope, array $teams, bool $inherited): array
  {
    $names = array_values(array_filter(match ($scope) {
      Scope::TEAM => array_map(static fn (Team $team): string => $team->getName(), $teams),
      Scope::ORGANIZATION => [$element->getPermissionCollection()?->getOrganizationName()],
      default => [self::ownerOf($element)?->getUserIdentifier()],
    }));

    return ['scope' => $scope, 'name' => $names === [] ? null : implode(', ', $names), 'inherited' => $inherited, 'names' => $names];
  }

  /** @param list<Team> $teams of one organization */
  private function passes(User $user, Restrictable $element, string $scope, array $teams, bool $editing = false): bool
  {
    if ($scope === Scope::INHERIT || self::ownerOf($element) === $user) {
      return true;
    }
    if ($scope !== Scope::TEAM || $teams === []) {
      return false;
    }
    $role = $this->roles->forScope($user, $teams[0]->getOrganization(), ...$teams);

    return $role !== null && !($editing && $role === OrganizationRoles::VIEWER);
  }
}
