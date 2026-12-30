<?php

declare(strict_types=1);

namespace App\Identifier;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Between the UUIDs that URLs, forms and the API carry and the ids that the tables written through DBAL
 * (connectors, channels, notifications…) and the JSON columns keep. A mere translation, which gives no
 * access: whoever uses the id checks that it is the user's, as before.
 */
final class Uuids
{
  /** Those of symfony/uid, whatever their version, as PostgreSQL writes them. */
  public const string PATTERN = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

  /** Tables with a public identifier; also what keeps any other name out of the queries. */
  public const array TABLES = [
    'ai_comparison_analysis', 'ai_comparison_question', 'ai_connector', 'ai_snapshot_question', 'ai_usage', 'api_token', 'app_user',
    'audit_log', 'capture_schedule', 'capture_schedule_run', 'comparison', 'environment', 'notification', 'notification_channel',
    'organization', 'scenario', 'scenario_run', 'scenario_step', 'snapshot', 'source', 'source_folder', 'source_group',
    'source_group_comparison', 'source_group_snapshot', 'tag', 'team', 'url_rule', 'web_journey', 'web_journey_run',
  ];

  public function __construct(private readonly Connection $db)
  {
  }

  /** Whether a value of a request may be looked up: PostgreSQL refuses anything else with an error. */
  public static function isValid(mixed $value): bool
  {
    return is_string($value) && preg_match('/^'.self::PATTERN.'$/D', $value) === 1;
  }

  /** The value when it is a UUID, for a query that finds nothing otherwise. */
  public static function valid(mixed $value): ?string
  {
    return self::isValid($value) ? $value : null;
  }

  /** The id behind a UUID; null when it is malformed or unknown. */
  public function id(string $table, mixed $uuid): ?int
  {
    return $this->ids($table, [$uuid])[0] ?? null;
  }

  /**
   * The ids behind the UUIDs, in their order, those malformed or unknown left out.
   *
   * @param array<mixed> $uuids
   *
   * @return list<int>
   */
  public function ids(string $table, array $uuids): array
  {
    $uuids = array_values(array_filter($uuids, self::isValid(...)));
    if ($uuids === []) {
      return [];
    }
    $ids = $this->db->fetchAllKeyValue('SELECT uuid, id FROM '.self::table($table).' WHERE uuid IN (?)', [$uuids], [ArrayParameterType::STRING]);

    return array_values(array_map(static fn (string $uuid): int => (int) $ids[$uuid], array_filter($uuids, static fn (string $uuid): bool => isset($ids[$uuid]))));
  }

  /** The UUID of a row; null without one or once it is deleted. */
  public function uuid(string $table, ?int $id): ?string
  {
    return $id === null ? null : $this->uuids($table, [$id])[$id] ?? null;
  }

  /**
   * @param array<int|null> $ids
   *
   * @return array<int, string> by id, without the deleted ones
   */
  public function uuids(string $table, array $ids): array
  {
    $ids = array_values(array_unique(array_map('intval', array_filter($ids))));

    return $ids === [] ? [] : array_map('strval', $this->db->fetchAllKeyValue(
      'SELECT id, uuid FROM '.self::table($table).' WHERE id IN (?)',
      [$ids],
      [ArrayParameterType::INTEGER],
    ));
  }

  private static function table(string $table): string
  {
    return in_array($table, self::TABLES, true) ? $table : throw new \InvalidArgumentException("No public identifier in \"$table\".");
  }
}
