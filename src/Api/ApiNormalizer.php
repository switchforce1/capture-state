<?php

declare(strict_types=1);

namespace App\Api;

use App\Builder\ComparisonBuilder;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Environment\EnvironmentResolver;
use App\Identifier\Uuids;
use App\Permission\Permissions;

/**
 * Turns entities into the arrays the API and the MCP server return. A source is
 * described without the secrets of its request: neither header values, cookies,
 * query, body nor client options are ever exposed. Everything is named by its UUID ("id").
 */
final class ApiNormalizer
{
  /** @param Uuids|null $uuids of the connectors and channels, which a schedule keeps by id */
  public function __construct(private readonly ?Uuids $uuids = null)
  {
  }

  /** @return array<string, mixed> */
  public function collection(SourceGroup $group, bool $withSources = false): array
  {
    $data = [
      'id' => $group->getUuid(),
      'name' => $group->getName(),
      'description' => $group->getDescription(),
      'owner' => $group->getOwner()?->getUserIdentifier(),
      'organization' => $group->getOrganizationName(),
      // The names together; one by one in permissions.visibility.names.
      'team' => $group->getTeamName(),
      // Its own setting or what it inherits; "inherit" for editing: whoever sees it, as their role lets them.
      'permissions' => ['visibility' => Permissions::visibility($group), 'editing' => Permissions::editing($group)],
      'source_count' => $group->getSources()->count(),
      'default_environment' => $group->getDefaultEnvironment() === null ? null : ['id' => $group->getDefaultEnvironment()->getUuid(), 'name' => $group->getDefaultEnvironment()->getName()],
      'retention_days' => $group->getRetentionDays(),
      'comparison_rules' => $group->getComparisonRulesText(),
      'created_at' => self::date($group->getCreatedAt()),
      'updated_at' => self::date($group->getUpdatedAt()),
    ];
    if ($withSources) {
      $data['folders'] = array_map(static fn (SourceFolder $folder): array => [
        'id' => $folder->getUuid(),
        'name' => $folder->getName(),
        'parent_id' => $folder->getParent()?->getUuid(),
        'path' => (string) $folder,
      ], $group->getFolders()->toArray());
      $data['sources'] = array_map($this->source(...), $group->getSources()->toArray());
    }

    return $data;
  }

  /** @return array<string, mixed> plain variables only: secrets by name, never their value */
  public function environment(Environment $environment): array
  {
    return [
      'id' => $environment->getUuid(),
      'name' => $environment->getName(),
      'owner' => $environment->getOwner()?->getUserIdentifier(),
      'organization' => $environment->getOrganization()?->getName(),
      'team' => $environment->getTeam()?->getName(),
      'variables' => (object) $environment->getVariables(),
      'secret_names' => $environment->getSecretNames(),
      'updated_at' => self::date($environment->getUpdatedAt()),
    ];
  }

  /** @return array<string, mixed> */
  public function source(Source $source): array
  {
    return [
      'id' => $source->getUuid(),
      'label' => $source->getLabel(),
      'type' => $source->getTypeCode(),
      'method' => $source->getMethod(),
      'url' => $source->getUrl(),
      'collection' => self::reference($source->getSourceGroup()),
      // Its own setting or what it inherits; "inherit" for editing: whoever sees it, as their role lets them.
      'permissions' => ['visibility' => Permissions::visibility($source), 'editing' => Permissions::editing($source)],
      'folder' => $source->getFolder() === null ? null : ['id' => $source->getFolder()->getUuid(), 'path' => (string) $source->getFolder()],
      'tags' => array_values(array_map(static fn ($tag): string => (string) $tag->getLabel(), $source->getTags()->toArray())),
      // Names only: the values often hold credentials.
      'header_names' => self::headerNames($source),
      // Written through the API, never read back: only whether each part is set.
      'request' => [
        'cookies' => trim((string) $source->getCookies()) !== '',
        'query' => trim((string) $source->getQuery()) !== '',
        'body' => trim((string) $source->getBody()) !== '',
        'options' => trim((string) $source->getOptions()) !== '',
      ],
      'comparison_rules' => $source->getComparisonRulesText(),
      'response_schema' => $source->getResponseSchema() !== null,
      'created_at' => self::date($source->getCreatedAt()),
      'updated_at' => self::date($source->getUpdatedAt()),
    ];
  }

  /**
   * @param int|null $maxLength Content characters returned, from $offset; null returns all of it.
   *
   * @return array<string, mixed>
   */
  public function capture(Snapshot $snapshot, bool $withContent = false, ?int $maxLength = null, int $offset = 0): array
  {
    $source = $snapshot->getSource();
    $data = [
      'id' => $snapshot->getUuid(),
      // Kept for those who read it before every id became a UUID.
      'uuid' => $snapshot->getUuid(),
      'created_at' => self::date($snapshot->getCreatedAt()),
      'source' => $source === null ? null : ['id' => $source->getUuid(), 'label' => $source->getLabel(), 'type' => $source->getTypeCode()],
      // Its own setting or what it inherits; "inherit" for editing: whoever sees it, as their role lets them.
      'permissions' => ['visibility' => Permissions::visibility($snapshot), 'editing' => Permissions::editing($snapshot)],
      'collection_capture_id' => $snapshot->getSourceGroupSnapshot()?->getUuid(),
      'environment' => $snapshot->getEnvironmentName(),
      'status_code' => $snapshot->getStatusCode(),
      // Null for captures taken before they were recorded.
      'duration_ms' => $snapshot->getDurationMs(),
      'size' => $snapshot->getSize(),
      // The same response as the previous capture of the source; null when it was not checked.
      'unchanged' => $snapshot->isUnchanged(),
      'failed_checks' => $snapshot->getFailedChecks(),
    ];
    if ($withContent) {
      // A response may echo a secret of its environment: {{name}} instead, here as for the AI.
      $content = EnvironmentResolver::mask((string) $snapshot->getRawData(), $snapshot->getEnvironment());
      $length = mb_strlen($content);
      $offset = min(max(0, $offset), $length);
      $part = $maxLength === null ? mb_substr($content, $offset) : mb_substr($content, $offset, max(0, $maxLength));
      $data += [
        'response_headers' => json_decode(EnvironmentResolver::mask(json_encode($snapshot->getResponseHeaders(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $snapshot->getEnvironment()), true),
        'check_results' => $this->checkResults($snapshot->getCheckResults()),
        'content_length' => $length,
        'content_offset' => $offset,
        'content' => $part,
        'content_truncated' => $offset + mb_strlen($part) < $length,
      ];
    }

    return $data;
  }

  /** @return array<string, mixed> */
  public function collectionCapture(SourceGroupSnapshot $groupSnapshot, bool $withCaptures = false): array
  {
    $data = [
      'id' => $groupSnapshot->getUuid(),
      'name' => $groupSnapshot->getName(),
      'code' => $groupSnapshot->getCode(),
      'collection' => self::reference($groupSnapshot->getSourceGroup()),
      'environment' => $groupSnapshot->getEnvironmentName(),
      'capture_count' => $groupSnapshot->getSnapshots()->count(),
    ];
    if ($withCaptures) {
      $data['captures'] = array_map(fn (Snapshot $snapshot): array => $this->capture($snapshot), $groupSnapshot->getSnapshots()->toArray());
    }

    return $data;
  }

  /**
   * @param int|null $maxLength Characters of the differences (JSON) returned, from $offset; null returns them all.
   *
   * @return array<string, mixed>
   */
  public function comparison(Comparison $comparison, bool $withDifferences = false, ?int $maxLength = null, int $offset = 0): array
  {
    $differences = ComparisonBuilder::masked($comparison, (string) $comparison->getMainData());
    $data = [
      'id' => $comparison->getUuid(),
      'reason' => $comparison->getReason(),
      'created_at' => self::date($comparison->getCreatedAt()),
      'source' => $comparison->getSource() === null ? null : ['id' => $comparison->getSource()->getUuid(), 'label' => $comparison->getSource()->getLabel()],
      'capture1_id' => $comparison->getSnapshot1()?->getUuid(),
      'capture2_id' => $comparison->getSnapshot2()?->getUuid(),
      // Significant differences only: those left once the comparison rules are applied.
      'changed' => $comparison->isChanged(),
      'ignored_differences' => $comparison->getIgnoredDifferences(),
      // JSON only: fields removed and types changed; null for HTML and XML or before it was counted.
      'breaking_changes' => $comparison->getBreakingChanges(),
    ];
    if (!$withDifferences) {
      return $data;
    }
    if ($maxLength === null) {
      // Changed paths of capture 1 then of capture 2, as ComparisonBuilder wrote them.
      $data['differences'] = $differences === '' ? [] : json_decode($differences, true);

      return $data;
    }
    $length = mb_strlen($differences);
    $offset = min(max(0, $offset), $length);
    $part = mb_substr($differences, $offset, max(0, $maxLength));

    return $data + [
      'differences_length' => $length,
      'differences_offset' => $offset,
      'differences_json' => $part,
      'differences_truncated' => $offset + mb_strlen($part) < $length,
    ];
  }

  /** @return array<string, mixed> */
  public function collectionComparison(SourceGroupComparison $comparison): array
  {
    return [
      'id' => $comparison->getUuid(),
      'reason' => $comparison->getReason(),
      'code' => $comparison->getCode(),
      'collection_capture1' => self::reference($comparison->getSourceGroupSnapshot1()),
      'collection_capture2' => self::reference($comparison->getSourceGroupSnapshot2()),
    ];
  }

  /**
   * @param list<CaptureScheduleRun>|null $runs
   *
   * @return array<string, mixed>
   */
  public function schedule(CaptureSchedule $schedule, ?array $runs = null): array
  {
    $data = [
      'id' => $schedule->getUuid(),
      'name' => $schedule->getName(),
      'enabled' => $schedule->isEnabled(),
      'target_type' => $schedule->getTargetType(),
      'collection' => self::reference($schedule->getSourceGroup()),
      'source' => $schedule->getSource() === null ? null : ['id' => $schedule->getSource()->getUuid(), 'label' => $schedule->getSource()->getLabel()],
      'journey' => $schedule->getWebJourney() === null ? null : ['id' => $schedule->getWebJourney()->getUuid(), 'name' => $schedule->getWebJourney()->getName()],
      'scenario' => $schedule->getScenario() === null ? null : ['id' => $schedule->getScenario()->getUuid(), 'name' => $schedule->getScenario()->getName()],
      'owner' => $schedule->getOwner()?->getUserIdentifier(),
      'cron_expression' => $schedule->getCronExpression(),
      'timezone' => $schedule->getTimezone(),
      'comparison_mode' => $schedule->getComparisonMode(),
      'compared_source' => $schedule->getComparedSource() === null ? null : ['id' => $schedule->getComparedSource()->getUuid(), 'label' => $schedule->getComparedSource()->getLabel()],
      'reference_id' => $schedule->getReferenceSnapshot()?->getUuid() ?? $schedule->getReferenceGroupSnapshot()?->getUuid(),
      'environment' => $schedule->getEnvironment() === null ? null : ['id' => $schedule->getEnvironment()->getUuid(), 'name' => $schedule->getEnvironment()->getName()],
      'compared_environment' => $schedule->getComparedEnvironment() === null ? null : ['id' => $schedule->getComparedEnvironment()->getUuid(), 'name' => $schedule->getComparedEnvironment()->getName()],
      'ai_analysis' => $schedule->isAiAnalysis(),
      'ai_mode' => $schedule->getAiMode(),
      'ai_connector_id' => $this->uuids?->uuid('ai_connector', $schedule->getAiConnectorId()),
      'ai_token_limit' => $schedule->getAiTokenLimit(),
      'check_count' => count($schedule->getChecks()),
      'checks' => $this->rules($schedule->getChecks()),
      'notify' => $schedule->getNotify(),
      'channel_ids' => array_values($this->uuids?->uuids('notification_channel', $schedule->getChannelIds()) ?? []),
      'next_run_at' => self::date($schedule->getNextRunAt()),
      'last_run_at' => self::date($schedule->getLastRunAt()),
      'last_status' => $schedule->getLastStatus(),
      'last_message' => $schedule->getLastMessage(),
    ];
    if ($runs !== null) {
      $data['runs'] = array_map($this->run(...), $runs);
    }

    return $data;
  }

  /** @return array<string, mixed> */
  public function run(CaptureScheduleRun $run): array
  {
    return [
      'id' => $run->getUuid(),
      'manual' => $run->isManual(),
      'status' => $run->getStatus(),
      'queued_at' => self::date($run->getQueuedAt()),
      'started_at' => self::date($run->getStartedAt()),
      'finished_at' => self::date($run->getFinishedAt()),
      'message' => $run->getMessage(),
      'capture_id' => $run->getSnapshot()?->getUuid(),
      'collection_capture_id' => $run->getGroupSnapshot()?->getUuid(),
      'comparison_id' => $run->getComparison()?->getUuid(),
      'collection_comparison_id' => $run->getGroupComparison()?->getUuid(),
      'journey_run' => $run->getJourneyRun() === null ? null : ['id' => $run->getJourneyRun()->getUuid(), 'status' => $run->getJourneyRun()->getStatus(), 'steps' => count($run->getJourneyRun()->getSteps())],
      'scenario_run' => $run->getScenarioRun() === null ? null : ['id' => $run->getScenarioRun()->getUuid(), 'status' => $run->getScenarioRun()->getStatus()] + $run->getScenarioRun()->getTally(),
      'failed_checks' => $run->getFailedChecks(),
      'ai_analyses' => $run->getAiAnalyses(),
      'changed_comparisons' => $run->getChangedComparisons(),
      'breaking_changes' => $run->getBreakingChanges(),
      'outcome' => $run->getOutcome(),
    ];
  }

  /**
   * One run as a pipeline follows it: its schedule, its outcome and the checks that failed.
   *
   * @return array<string, mixed>
   */
  public function runDetail(CaptureScheduleRun $run, string $url): array
  {
    $failed = array_values(array_filter($run->getCheckResults(), static fn (array $result): bool => !$result['passed']));

    return [
      'schedule' => ['id' => $run->getSchedule()->getUuid(), 'name' => $run->getSchedule()->getName()],
      ...$this->run($run),
      'done' => $run->getOutcome() !== 'pending',
      'url' => $url,
      'failed_check_details' => array_map(static fn (array $result): array => [
        'source' => $result['source'] ?? null,
        'kind' => $result['rule']['kind'] ?? 'path',
        'target' => $result['rule']['target'] ?? null,
        'path' => $result['rule']['path'] ?? null,
        'operator' => $result['rule']['operator'] ?? null,
        'value' => isset($result['rule']['value']) ? mb_substr((string) $result['rule']['value'], 0, 200) : null,
        'actual' => isset($result['actual']) ? mb_substr((string) $result['actual'], 0, 200) : null,
        'reason' => $result['reason'] ?? null,
      ], array_slice($failed, 0, 50)),
    ];
  }

  /**
   * A notification row of NotificationRepository::list().
   *
   * @param array<string, mixed> $row
   *
   * @return array<string, mixed>
   */
  public function notification(array $row): array
  {
    return [
      'id' => $row['uuid'],
      'type' => $row['type'],
      'subject' => $row['subject'],
      'status' => $row['status'],
      'body' => $row['body'],
      'read' => $row['read_at'] !== null,
      'created_at' => self::date($row['created_at']),
      'read_at' => self::date($row['read_at']),
      'schedule_id' => $row['schedule_uuid'],
      'run_id' => $row['run_uuid'],
      'capture_id' => $row['snapshot_uuid'] ?? null,
      'collection_capture_id' => $row['group_snapshot_uuid'] ?? null,
      'comparison_id' => $row['comparison_uuid'] ?? null,
      'collection_comparison_id' => $row['group_comparison_uuid'] ?? null,
    ];
  }

  /** @return array{id: string, name: string|null}|null */
  private static function reference(SourceGroup|SourceGroupSnapshot|null $entity): ?array
  {
    return $entity === null ? null : ['id' => $entity->getUuid(), 'name' => $entity->getName()];
  }

  /** @return list<string> */
  private static function headerNames(Source $source): array
  {
    try {
      return array_column($source->getHeaderEntries(), 'key');
    } catch (\JsonException|\UnexpectedValueException) {
      return [];
    }
  }

  /**
   * The rules of a schedule, whose connector is kept by id.
   *
   * @param list<array<string, mixed>> $rules
   *
   * @return list<array<string, mixed>>
   */
  private function rules(array $rules): array
  {
    $uuids = $this->uuids?->uuids('ai_connector', array_column($rules, 'connector')) ?? [];

    return array_map(static fn (array $rule): array => isset($rule['connector']) ? ['connector' => $uuids[$rule['connector']] ?? null] + $rule : $rule, $rules);
  }

  /**
   * @param list<array<string, mixed>>|null $results
   *
   * @return list<array<string, mixed>>|null
   */
  private function checkResults(?array $results): ?array
  {
    return $results === null ? null : array_map(
      fn (array $result): array => isset($result['rule']['connector']) ? ['rule' => $this->rules([$result['rule']])[0]] + $result : $result,
      $results,
    );
  }

  private static function date(\DateTimeInterface|string|null $date): ?string
  {
    if (is_string($date)) {
      $date = new \DateTimeImmutable($date);
    }

    return $date?->format(\DateTimeInterface::ATOM);
  }
}
