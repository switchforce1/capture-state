<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * The tokens of each AI call, see App\Ai\AiUsage (table ai_usage, outside the mapping).
 * Every read is scoped to one user, or to one schedule for its ceiling.
 */
final class AiUsageRepository
{
  /** Months shown on the usage page, the current one included. */
  public const MONTHS = 12;

  public function __construct(private readonly Connection $db)
  {
  }

  public function record(int $userId, ?int $connectorId, string $provider, string $model, string $feature, ?int $scheduleId, int $input, int $output): void
  {
    $this->db->executeStatement(
      'INSERT INTO ai_usage (user_id, connector_id, provider, model, feature, schedule_id, input_tokens, output_tokens, created_at)
       VALUES (?, (SELECT id FROM ai_connector WHERE id = ? AND user_id = ?), ?, ?, ?, (SELECT id FROM capture_schedule WHERE id = ?), ?, ?, CURRENT_TIMESTAMP)',
      [$userId, $connectorId, $userId, mb_substr($provider, 0, 20), mb_substr($model, 0, 160), mb_substr($feature, 0, 20), $scheduleId, max(0, $input), max(0, $output)],
    );
  }

  /** The tokens a schedule's AI calls used this calendar month. */
  public function scheduleTokensThisMonth(int $scheduleId): int
  {
    return (int) $this->db->fetchOne(
      "SELECT COALESCE(SUM(input_tokens + output_tokens), 0) FROM ai_usage WHERE schedule_id = ? AND created_at >= date_trunc('month', CURRENT_TIMESTAMP)",
      [$scheduleId],
    );
  }

  /**
   * The user's calls by month and connector, the newest month first.
   *
   * @return list<array{month: string, connector_id: ?int, name: ?string, provider: string, model: string, calls: int, input: int, output: int}>
   */
  public function monthly(int $userId): array
  {
    return array_map(static fn (array $row): array => [
      'month' => substr((string) $row['month'], 0, 7),
      'connector_id' => $row['connector_id'] === null ? null : (int) $row['connector_id'],
      'name' => $row['name'],
      'provider' => (string) $row['provider'],
      'model' => (string) $row['model'],
      'calls' => (int) $row['calls'],
      'input' => (int) $row['input'],
      'output' => (int) $row['output'],
    ], $this->db->fetchAllAssociative(
      "SELECT to_char(date_trunc('month', u.created_at), 'YYYY-MM') AS month, u.connector_id, c.name, u.provider, u.model,
         COUNT(*) AS calls, SUM(u.input_tokens) AS input, SUM(u.output_tokens) AS output
       FROM ai_usage u LEFT JOIN ai_connector c ON c.id = u.connector_id AND c.user_id = u.user_id
       WHERE u.user_id = ? AND u.created_at >= date_trunc('month', CURRENT_TIMESTAMP) - make_interval(months => ?)
       GROUP BY 1, u.connector_id, c.name, u.provider, u.model
       ORDER BY 1 DESC, SUM(u.input_tokens + u.output_tokens) DESC, c.name",
      [$userId, self::MONTHS - 1],
    ));
  }

  /**
   * The user's calls of one month by feature and by schedule.
   *
   * @return array{features: list<array{feature: string, calls: int, tokens: int}>, schedules: list<array{schedule_uuid: ?string, name: ?string, calls: int, tokens: int}>}
   */
  public function details(int $userId, string $month): array
  {
    $where = "u.user_id = ? AND date_trunc('month', u.created_at) = to_date(?, 'YYYY-MM')";
    $features = $this->db->fetchAllAssociative(
      "SELECT u.feature, COUNT(*) AS calls, SUM(u.input_tokens + u.output_tokens) AS tokens FROM ai_usage u WHERE $where GROUP BY u.feature ORDER BY 3 DESC, 1",
      [$userId, $month],
    );
    $schedules = $this->db->fetchAllAssociative(
      "SELECT u.schedule_id, s.uuid AS schedule_uuid, s.name, COUNT(*) AS calls, SUM(u.input_tokens + u.output_tokens) AS tokens
       FROM ai_usage u LEFT JOIN capture_schedule s ON s.id = u.schedule_id
       WHERE $where AND u.schedule_id IS NOT NULL GROUP BY u.schedule_id, s.uuid, s.name ORDER BY 4 DESC, 2",
      [$userId, $month],
    );

    return [
      'features' => array_map(static fn (array $row): array => ['feature' => (string) $row['feature'], 'calls' => (int) $row['calls'], 'tokens' => (int) $row['tokens']], $features),
      'schedules' => array_map(static fn (array $row): array => ['schedule_uuid' => $row['schedule_uuid'], 'name' => $row['name'], 'calls' => (int) $row['calls'], 'tokens' => (int) $row['tokens']], $schedules),
    ];
  }
}
