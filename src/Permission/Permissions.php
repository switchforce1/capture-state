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
 * a group or to its owner, never open it: what a user may do needs every element up to the collection.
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
    foreach (self::chain($element) as $link) {
      if (!$this->passes($user, $link, $link->getEditing(), $link->getEditingTeam(), editing: true)) {
        return false;
      }
    }

    return true;
  }

  /** Whether what restricts the element lets the user see it, given that they see its collection. */
  public function allowsSeeing(User $user, Restrictable $element): bool
  {
    foreach (self::chain($element) as $link) {
      if ($link instanceof SourceGroup) {
        // The rights of a shared collection are the filter's; a private one is its owner's.
        if ($link->getVisibility() === Scope::PRIVATE && self::ownerOf($link) !== $user) {
          return false;
        }
      } elseif (!$this->passes($user, $link, $link->getVisibility(), $link->getVisibilityTeam())) {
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
   * @return array{scope: string, name: ?string, inherited: bool} the name of the organization, group or owner
   */
  public static function visibility(Restrictable $element): array
  {
    foreach (self::chain($element) as $link) {
      // The group of an element of a collection made private since sees neither.
      if ($link->getVisibility() === Scope::TEAM && $link->getPermissionCollection()?->getVisibility() === Scope::PRIVATE) {
        continue;
      }
      if ($link->getVisibility() !== Scope::INHERIT) {
        return self::describe($link, $link->getVisibility(), $link->getVisibilityTeam(), $link !== $element);
      }
    }

    return ['scope' => Scope::PRIVATE, 'name' => null, 'inherited' => true];
  }

  /** @return array{scope: string, name: ?string, inherited: bool} INHERIT: everyone who sees it, as their role lets them */
  public static function editing(Restrictable $element): array
  {
    foreach (self::chain($element) as $link) {
      if ($link->getEditing() !== Scope::INHERIT) {
        return self::describe($link, $link->getEditing(), $link->getEditingTeam(), $link !== $element);
      }
    }

    return ['scope' => Scope::INHERIT, 'name' => null, 'inherited' => !$element instanceof SourceGroup];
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

  /** @return array{scope: string, name: ?string, inherited: bool} */
  private static function describe(Restrictable $element, string $scope, ?Team $team, bool $inherited): array
  {
    return [
      'scope' => $scope,
      'name' => match ($scope) {
        Scope::TEAM => $team?->getName(),
        Scope::ORGANIZATION => $element->getPermissionCollection()?->getOrganizationName(),
        default => self::ownerOf($element)?->getUserIdentifier(),
      },
      'inherited' => $inherited,
    ];
  }

  private function passes(User $user, Restrictable $element, string $scope, ?Team $team, bool $editing = false): bool
  {
    if ($scope === Scope::INHERIT || self::ownerOf($element) === $user) {
      return true;
    }
    if ($scope !== Scope::TEAM || $team === null) {
      return false;
    }
    $role = $this->roles->forScope($user, $team->getOrganization(), $team);

    return $role !== null && !($editing && $role === OrganizationRoles::VIEWER);
  }
}
