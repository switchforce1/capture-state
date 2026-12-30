<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Snapshot;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** The conversation with the AI about a capture: every question and its answer, oldest first, visible to whoever can see the capture. */
final class AiSnapshotQuestionRepository
{
  public function __construct(private readonly Connection $db)
  {
  }

  /** @return int the id of the recorded question */
  public function record(Snapshot $snapshot, User $author, string $question, bool $inScope, string $provider, string $model, string $locale, string $markdown): int
  {
    return (int) $this->db->fetchOne(
      'INSERT INTO ai_snapshot_question (snapshot_id, user_id, question, in_scope, provider, model, locale, markdown, created_at)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) RETURNING id',
      [$snapshot->getId(), $author->getId(), $question, $inScope, $provider, $model, $locale, $markdown],
      [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::BOOLEAN],
    );
  }

  /**
   * @return list<array{id: int, uuid: string, user_id: int|null, author: string|null, question: string, in_scope: bool, provider: string|null,
   *   model: string|null, locale: string|null, markdown: string, created_at: string}>
   */
  public function listFor(Snapshot $snapshot): array
  {
    return array_map(static function (array $row): array {
      $row['id'] = (int) $row['id'];
      $row['user_id'] = $row['user_id'] === null ? null : (int) $row['user_id'];
      $row['in_scope'] = in_array($row['in_scope'], [true, 1, '1', 't', 'true'], true);

      return $row;
    }, $this->db->fetchAllAssociative(
      'SELECT q.id, q.uuid, q.user_id, u.email AS author, q.question, q.in_scope, q.provider, q.model, q.locale, q.markdown, q.created_at
       FROM ai_snapshot_question q LEFT JOIN app_user u ON u.id = q.user_id
       WHERE q.snapshot_id = ? ORDER BY q.created_at, q.id',
      [$snapshot->getId()],
    ));
  }

  /** Only the author can delete a question. @return bool whether one was deleted */
  public function delete(Snapshot $snapshot, User $author, int $id): bool
  {
    return $this->db->executeStatement(
      'DELETE FROM ai_snapshot_question WHERE id = ? AND snapshot_id = ? AND user_id = ?',
      [$id, $snapshot->getId(), $author->getId()],
    ) > 0;
  }
}
