<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Team;
use App\Organization\OrganizationRoles;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * The members of a group, filtered, sorted and paged by the database: team_member.role is outside the
 * Doctrine mapping (OrganizationRoles). Who may read them is checked by the caller.
 */
final class TeamMemberRepository
{
  /** Sortable columns; roles from the least to the most rights. */
  public const array SORTS = [
    'email' => 'u.email',
    'role' => "CASE m.role WHEN 'viewer' THEN 1 WHEN 'editor' THEN 2 ELSE 3 END",
  ];

  public function __construct(private readonly Connection $db)
  {
  }

  /** @param string $email part of the address, any case; empty for all */
  public function count(Team $team, string $email = '', ?string $role = null): int
  {
    return (int) $this->query($team, $email, $role)->select('COUNT(*)')->fetchOne();
  }

  /** @return list<array{id: int, uuid: string, email: string, role: string}> */
  public function search(Team $team, string $email, ?string $role, string $sort, bool $descending, int $limit, int $offset): array
  {
    $rows = $this->query($team, $email, $role)
      ->select('u.id', 'u.uuid', 'u.email', 'm.role')
      ->orderBy(self::SORTS[$sort], $descending ? 'DESC' : 'ASC')
      // Members of the same role keep one order from a page to the next.
      ->addOrderBy('u.email', 'ASC')
      ->setMaxResults($limit)
      ->setFirstResult($offset)
      ->fetchAllAssociative();

    return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'uuid' => (string) $row['uuid'], 'email' => (string) $row['email'], 'role' => (string) $row['role']], $rows);
  }

  private function query(Team $team, string $email, ?string $role): QueryBuilder
  {
    $query = $this->db->createQueryBuilder()
      ->from('team_member', 'm')
      ->join('m', 'app_user', 'u', 'u.id = m.user_id')
      ->where('m.team_id = :team')
      ->setParameter('team', $team->getId());
    if ($email !== '') {
      // What the user types is text, not a pattern.
      $query->andWhere('u.email ILIKE :email')->setParameter('email', '%'.addcslashes($email, '%_\\').'%');
    }
    if ($role !== null && OrganizationRoles::isValid($role)) {
      $query->andWhere('m.role = :role')->setParameter('role', $role);
    }

    return $query;
  }
}
