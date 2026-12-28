<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Reads the rules of App\Http\UrlBlocklist for its checks (entity UrlRule, through DBAL): the application's
 * (no organization), an organization's, or one of its groups' (both). UrlRuleCrudController changes them.
 */
final class UrlRuleRepository
{
  /** For the application, an organization with all its groups. */
  public const int MAX_RULES = 500;

  private const string SELECT = "SELECT rule.id, rule.kind, rule.value, rule.reason,
      CASE WHEN rule.team_id IS NOT NULL THEN 'team' WHEN rule.organization_id IS NOT NULL THEN 'organization' ELSE 'application' END AS scope,
      COALESCE(team.name, organization.name) AS scope_name
    FROM url_rule rule
    LEFT JOIN organization ON organization.id = rule.organization_id
    LEFT JOIN team ON team.id = rule.team_id";

  public function __construct(private readonly Connection $db)
  {
  }

  /**
   * The rules for a collection of this organization shared with these groups, the application's first.
   *
   * @param list<int> $teamIds
   *
   * @return list<array<string, mixed>>
   */
  public function applyingTo(?int $organizationId, array $teamIds): array
  {
    return $this->db->fetchAllAssociative(
      self::SELECT.' WHERE rule.organization_id IS NULL
        OR (rule.organization_id = :organization AND (rule.team_id IS NULL OR rule.team_id IN (:teams)))
        ORDER BY rule.organization_id NULLS FIRST, rule.team_id NULLS FIRST, rule.id',
      ['organization' => $organizationId, 'teams' => $teamIds === [] ? [0] : $teamIds],
      ['teams' => ArrayParameterType::INTEGER],
    );
  }

  /** Whether another rule already says the same for the same scope. */
  public function exists(?int $organizationId, ?int $teamId, string $kind, string $value, ?int $exceptId = null): bool
  {
    return (bool) $this->db->fetchOne(
      'SELECT EXISTS (SELECT 1 FROM url_rule WHERE organization_id IS NOT DISTINCT FROM CAST(:organization AS INT) AND team_id IS NOT DISTINCT FROM CAST(:team AS INT)
        AND kind = :kind AND value = :value AND id <> :id)',
      ['organization' => $organizationId, 'team' => $teamId, 'kind' => $kind, 'value' => $value, 'id' => $exceptId ?? 0],
    );
  }

  public function count(?int $organizationId): int
  {
    return (int) $this->db->fetchOne('SELECT COUNT(*) FROM url_rule WHERE organization_id IS NOT DISTINCT FROM CAST(:organization AS INT)', ['organization' => $organizationId]);
  }
}
