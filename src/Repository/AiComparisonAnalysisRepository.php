<?php

namespace App\Repository;

use App\Entity\Comparison;
use App\Entity\User;
use Doctrine\DBAL\Connection;

/** Every AI analysis run on a comparison, newest first, visible to whoever can see the comparison. */
final class AiComparisonAnalysisRepository
{
  public const string MODE_DIFF = 'diff';
  public const string MODE_CAPTURES = 'captures';

  public function __construct(private readonly Connection $db)
  {
  }

  /** @return int the id of the recorded analysis */
  public function record(Comparison $comparison, User $author, string $mode, string $provider, string $model, string $locale, string $markdown): int
  {
    return (int) $this->db->fetchOne(
      'INSERT INTO ai_comparison_analysis (comparison_id, user_id, mode, provider, model, locale, markdown, created_at)
       VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) RETURNING id',
      [$comparison->getId(), $author->getId(), $mode, $provider, $model, $locale, $markdown],
    );
  }

  /**
   * @return list<array{id: int, uuid: string, user_id: int|null, author: string|null, mode: string|null, provider: string|null,
   *   model: string|null, locale: string|null, markdown: string, created_at: string}>
   */
  public function listFor(Comparison $comparison): array
  {
    return array_map(static function (array $row): array {
      $row['id'] = (int) $row['id'];
      $row['user_id'] = $row['user_id'] === null ? null : (int) $row['user_id'];

      return $row;
    }, $this->db->fetchAllAssociative(
      'SELECT a.id, a.uuid, a.user_id, u.email AS author, a.mode, a.provider, a.model, a.locale, a.markdown, a.created_at
       FROM ai_comparison_analysis a LEFT JOIN app_user u ON u.id = a.user_id
       WHERE a.comparison_id = ? ORDER BY a.created_at DESC, a.id DESC',
      [$comparison->getId()],
    ));
  }

  public function countFor(Comparison $comparison): int
  {
    return (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_comparison_analysis WHERE comparison_id = ?', [$comparison->getId()]);
  }

  /** Only the author can delete an analysis. @return bool whether one was deleted */
  public function delete(Comparison $comparison, User $author, int $id): bool
  {
    return $this->db->executeStatement(
      'DELETE FROM ai_comparison_analysis WHERE id = ? AND comparison_id = ? AND user_id = ?',
      [$id, $comparison->getId(), $author->getId()],
    ) > 0;
  }
}
