<?php

namespace App\Repository;

use App\Entity\Comparison;
use App\Entity\User;
use Doctrine\DBAL\Connection;

final class AiComparisonReportRepository
{
  public function __construct(private readonly Connection $db)
  {
  }

  /** @return array{markdown: string, saved_at: string}|null */
  public function findFor(Comparison $comparison, User $user): ?array
  {
    return $this->db->fetchAssociative(
      'SELECT markdown, saved_at FROM ai_comparison_report WHERE comparison_id = ? AND user_id = ?',
      [$comparison->getId(), $user->getId()],
    ) ?: null;
  }

  public function save(Comparison $comparison, User $user, string $markdown): void
  {
    $this->db->executeStatement(
      'INSERT INTO ai_comparison_report (comparison_id, user_id, markdown, saved_at)
       VALUES (?, ?, ?, CURRENT_TIMESTAMP)
       ON CONFLICT (comparison_id, user_id)
       DO UPDATE SET markdown = EXCLUDED.markdown, saved_at = EXCLUDED.saved_at',
      [$comparison->getId(), $user->getId(), $markdown],
    );
  }
}
