<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * The organization and the environment each user chose to work in (table user_workspace), kept from one
 * sign-in to the next. App\Workspace\Workspace checks that the user still has access to them.
 */
final class WorkspaceRepository
{
  public function __construct(private readonly Connection $db)
  {
  }

  /** @return array{organization: ?int, environment: ?int} */
  public function find(int $userId): array
  {
    $row = $this->db->fetchAssociative('SELECT organization_id, environment_id FROM user_workspace WHERE user_id = ?', [$userId]) ?: [];

    return [
      'organization' => isset($row['organization_id']) ? (int) $row['organization_id'] : null,
      'environment' => isset($row['environment_id']) ? (int) $row['environment_id'] : null,
    ];
  }

  public function save(int $userId, ?int $organizationId, ?int $environmentId): void
  {
    $this->db->executeStatement(
      'INSERT INTO user_workspace (user_id, organization_id, environment_id) VALUES (?, ?, ?)
       ON CONFLICT (user_id) DO UPDATE SET organization_id = EXCLUDED.organization_id, environment_id = EXCLUDED.environment_id',
      [$userId, $organizationId, $environmentId],
    );
  }
}
