<?php

declare(strict_types=1);

namespace App\Organization;

use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Roles in an organization: viewer (read only), editor (the default, what every member could do before
 * roles) or admin (also manages members, groups and roles, and reads the audit log). A member holds a
 * role in the organization (organization_member.role) and in each of its groups (team_member.role).
 *
 * The role on a collection is the highest of those that let the user see it: the highest of its groups' for a
 * collection shared with groups, the organization's and those of all its groups for one shared with the whole
 * organization; an organization admin keeps that role in the groups they belong to. The owner of the
 * collection and the owner of the organization have every right. Visibility itself stays with the
 * capture_access filter: a role only takes rights away.
 *
 * The columns are written by DBAL, beside the ManyToMany mappings of Organization and Team.
 */
final class OrganizationRoles implements ResetInterface
{
  public const string VIEWER = 'viewer';
  public const string EDITOR = 'editor';
  public const string ADMIN = 'admin';
  /** Every right: the owner of the collection or of the organization. */
  public const string OWNER = 'owner';

  public const array ROLES = [self::VIEWER, self::EDITOR, self::ADMIN];
  private const array RANKS = [self::VIEWER => 1, self::EDITOR => 2, self::ADMIN => 3, self::OWNER => 4];

  /** @var array<string, ?string> */
  private array $cache = [];

  public function __construct(private readonly Connection $db)
  {
  }

  /**
   * The user's role on a collection, null when they do not see it. An application administrator reads those
   * nothing shares with them.
   */
  public function forCollection(User $user, SourceGroup $group): ?string
  {
    return $this->sharedRole($user, $group) ?? ($user->isAdministrator() ? self::VIEWER : null);
  }

  /** The role its owner, its organization or its groups give, null when nothing shares it with the user. */
  public function sharedRole(User $user, SourceGroup $group): ?string
  {
    if ($group->getOwner() === $user) {
      return self::OWNER;
    }

    return $this->forScope($user, $group->getOrganization(), ...$group->getTeams());
  }

  public function forEnvironment(User $user, Environment $environment): ?string
  {
    if ($environment->getOwner() === $user) {
      return self::OWNER;
    }

    return $this->forScope($user, $environment->getOrganization(), ...array_filter([$environment->getTeam()]));
  }

  /** Whether the user may change what the collection holds and run its captures. */
  public function canEdit(User $user, SourceGroup $group): bool
  {
    return $this->forCollection($user, $group) !== self::VIEWER;
  }

  /** The owner, or a member given the admin role in the organization itself. */
  public function isAdmin(User $user, Organization $organization): bool
  {
    return $organization->getOwner() === $user || $this->direct($user, $organization) === self::ADMIN;
  }

  /**
   * Whether the user manages the organization itself, its groups, members and roles: its admins, and the
   * application administrators for all of them. It gives no right to change its collections.
   */
  public function manages(User $user, Organization $organization): bool
  {
    return $user->isAdministrator() || $this->isAdmin($user, $organization);
  }

  /** @param Team ...$teams the groups of the organization it is shared with, none for all of it */
  public function forScope(User $user, ?Organization $organization, Team ...$teams): ?string
  {
    if ($organization === null) {
      return null;
    }
    if ($organization->getOwner() === $user) {
      return self::OWNER;
    }
    $ids = array_map(static fn (Team $team): ?int => $team->getId(), array_values($teams));
    sort($ids);
    $key = $user->getId().':'.$organization->getId().':'.implode(',', $ids);
    if (array_key_exists($key, $this->cache)) {
      return $this->cache[$key];
    }
    $direct = $this->direct($user, $organization);
    if ($ids !== []) {
      $roles = $this->db->fetchFirstColumn('SELECT role FROM team_member WHERE team_id IN (?) AND user_id = ?', [$ids, $user->getId()], [ArrayParameterType::INTEGER]);
      $roles = $roles === [] ? [] : [...$roles, ...($direct === self::ADMIN ? [self::ADMIN] : [])];
    } else {
      $roles = $this->db->fetchFirstColumn(
        'SELECT m.role FROM team_member m JOIN team t ON t.id = m.team_id WHERE t.organization_id = ? AND m.user_id = ?',
        [$organization->getId(), $user->getId()],
      );
      if ($direct !== null) {
        $roles[] = $direct;
      }
    }

    return $this->cache[$key] = self::highest($roles);
  }

  /** @return array<int, string> the role of each direct member, by user id */
  public function organizationRoles(Organization $organization): array
  {
    return array_map('strval', $this->db->fetchAllKeyValue('SELECT user_id, role FROM organization_member WHERE organization_id = ?', [$organization->getId()]));
  }

  /** @return array<int, string> the role of each member of the group, by user id */
  public function teamRoles(Team $team): array
  {
    return array_map('strval', $this->db->fetchAllKeyValue('SELECT user_id, role FROM team_member WHERE team_id = ?', [$team->getId()]));
  }

  /** Sets the role of a member already added; false when they are not one. */
  public function setRole(Organization|Team $target, User $member, string $role): bool
  {
    if (!in_array($role, self::ROLES, true)) {
      throw new \InvalidArgumentException("Unknown role $role.");
    }
    $this->cache = [];

    return $target instanceof Team
      ? $this->db->update('team_member', ['role' => $role], ['team_id' => $target->getId(), 'user_id' => $member->getId()]) > 0
      : $this->db->update('organization_member', ['role' => $role], ['organization_id' => $target->getId(), 'user_id' => $member->getId()]) > 0;
  }

  public function reset(): void
  {
    $this->cache = [];
  }

  public static function isValid(mixed $role): bool
  {
    return in_array($role, self::ROLES, true);
  }

  private function direct(User $user, Organization $organization): ?string
  {
    $role = $this->db->fetchOne('SELECT role FROM organization_member WHERE organization_id = ? AND user_id = ?', [$organization->getId(), $user->getId()]);

    return $role === false ? null : (string) $role;
  }

  /** @param list<string> $roles */
  private static function highest(array $roles): ?string
  {
    $best = null;
    foreach ($roles as $role) {
      if ($best === null || (self::RANKS[$role] ?? 0) > self::RANKS[$best]) {
        $best = isset(self::RANKS[$role]) ? $role : $best;
      }
    }

    return $best;
  }
}
