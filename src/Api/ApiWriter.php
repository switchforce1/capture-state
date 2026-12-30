<?php

declare(strict_types=1);

namespace App\Api;

use App\Check\CheckRule;
use App\Entity\CaptureSchedule;
use App\Entity\Scenario;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupSnapshot;
use App\Entity\SourceType;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Organization\CollectionAccess;
use App\Repository\AiConnectorRepository;
use App\Repository\NotificationChannelRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * What the API and the MCP server create and change: collections, sources and schedules, as their
 * admin forms do. Every target is found through the capture_access filter, environments among those
 * the user sees, connectors and channels among the schedule owner's; the entities' own constraints
 * decide what is valid. A source's request (headers, cookies, query, body, options) is accepted but
 * never returned: ApiNormalizer only tells whether each part is set. Each write counts against
 * limiter.api_action.
 *
 * A write replaces only the fields it is given; null clears an optional one.
 */
final class ApiWriter
{
  public const int MAX_NAME_LENGTH = 255;
  public const int MAX_LABEL_LENGTH = 255;
  public const int MAX_URL_LENGTH = 255;
  public const int MAX_TEXT_LENGTH = 20000;
  public const int MAX_REQUEST_LENGTH = 100000;

  public const array METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

  /** The fields of each write, which any other key refuses. */
  public const array COLLECTION_FIELDS = ['name', 'description', 'retention_days', 'default_environment', 'comparison_rules'];
  public const array SOURCE_FIELDS = ['collection_id', 'label', 'url', 'type', 'method', 'folder_id', 'headers', 'cookies', 'query', 'body', 'options', 'comparison_rules', 'response_schema'];
  public const array SCHEDULE_FIELDS = [
    'name', 'target_type', 'target_id', 'cron_expression', 'timezone', 'enabled', 'environment', 'comparison_mode', 'reference_id',
    'compared_source_id', 'compared_environment', 'checks', 'notify', 'channel_ids', 'ai_analysis', 'ai_mode', 'ai_connector_id', 'ai_token_limit',
  ];

  public function __construct(
    private readonly ApiReader $reader,
    private readonly ApiNormalizer $normalizer,
    private readonly EntityManagerInterface $entityManager,
    private readonly ValidatorInterface $validator,
    private readonly AiConnectorRepository $connectors,
    private readonly NotificationChannelRepository $channels,
    private readonly TranslatorInterface $translator,
    #[Autowire(service: 'limiter.api_action')]
    private readonly RateLimiterFactoryInterface $limiter,
    private readonly ?CollectionAccess $access = null,
  ) {
  }

  /** @param array<string, mixed> $data */
  public function createCollection(User $user, array $data): array
  {
    self::known($data, self::COLLECTION_FIELDS);
    self::require($data, ['name']);
    $group = new SourceGroup();
    $group->setOwner($user);
    $this->fillCollection($user, $group, $data);

    return $this->save($user, $group, fn (): array => $this->normalizer->collection($group, withSources: true));
  }

  /** @param array<string, mixed> $data */
  public function updateCollection(User $user, mixed $id, array $data): array
  {
    $group = $this->reader->findCollection($id);
    $this->access?->denyUnlessEditable($group);
    self::known($data, self::COLLECTION_FIELDS);
    $this->fillCollection($user, $group, $data);

    return $this->save($user, $group, fn (): array => $this->normalizer->collection($group, withSources: true));
  }

  /** @param array<string, mixed> $data */
  public function createSource(User $user, array $data): array
  {
    self::known($data, self::SOURCE_FIELDS);
    self::require($data, ['collection_id', 'label', 'url']);
    $source = (new Source())->setTypeCode(SourceType::JSON_URL->value);
    $group = $this->reader->findCollection($data['collection_id']);
    $this->access?->denyUnlessActionable($group);
    $group->addSource($source);
    $this->fillSource($source, $data);

    return $this->save($user, $source, fn (): array => $this->normalizer->source($source));
  }

  /** @param array<string, mixed> $data */
  public function updateSource(User $user, mixed $id, array $data): array
  {
    $source = $this->reader->findSource($id);
    $this->access?->denyUnlessEditable($source);
    self::known($data, self::SOURCE_FIELDS);
    if (array_key_exists('collection_id', $data) && $this->reader->id($data['collection_id'], 'collection_id', 'source_group') !== $source->getSourceGroup()?->getId()) {
      // Like the admin's form: a source stays in its collection, whose captures and schedules use it.
      throw ApiException::invalid('collection_id');
    }
    $this->fillSource($source, $data);

    return $this->save($user, $source, fn (): array => $this->normalizer->source($source));
  }

  /** @param array<string, mixed> $data */
  public function createSchedule(User $user, array $data): array
  {
    self::known($data, self::SCHEDULE_FIELDS);
    self::require($data, ['name', 'target_type', 'target_id', 'cron_expression']);
    $schedule = (new CaptureSchedule())->setOwner($user);
    $this->fillSchedule($user, $schedule, $data);

    return $this->saveSchedule($user, $schedule);
  }

  /** @param array<string, mixed> $data */
  public function updateSchedule(User $user, mixed $id, array $data): array
  {
    $schedule = $this->reader->findSchedule($id);
    $this->access?->denyUnlessEditable($schedule);
    self::known($data, self::SCHEDULE_FIELDS);
    if (array_key_exists('target_type', $data) xor array_key_exists('target_id', $data)) {
      // A new target is both: its type alone would keep a target of the other type.
      self::require($data, ['target_type', 'target_id']);
    }
    $this->fillSchedule($user, $schedule, $data);

    return $this->saveSchedule($user, $schedule);
  }

  /** @param array<string, mixed> $data */
  private function fillCollection(User $user, SourceGroup $group, array $data): void
  {
    if (array_key_exists('name', $data)) {
      $group->setName(self::text($data['name'], 'name', self::MAX_NAME_LENGTH, required: true));
    }
    if (array_key_exists('description', $data)) {
      // Shown as HTML by the admin: plain text only, escaped.
      $description = self::text($data['description'], 'description', self::MAX_TEXT_LENGTH);
      $group->setDescription($description === null ? null : nl2br(htmlspecialchars($description, ENT_QUOTES | ENT_HTML5, 'UTF-8'), false));
    }
    if (array_key_exists('retention_days', $data)) {
      $group->setRetentionDays($data['retention_days'] === null ? null : ApiReader::positive($data['retention_days'], 'retention_days'));
    }
    if (array_key_exists('default_environment', $data)) {
      $group->setDefaultEnvironment($data['default_environment'] === null || $data['default_environment'] === ''
        ? null
        : $this->reader->findEnvironment($user, $data['default_environment'], 'default_environment'));
    }
    if (array_key_exists('comparison_rules', $data)) {
      $group->setComparisonRulesText(self::text($data['comparison_rules'], 'comparison_rules', self::MAX_TEXT_LENGTH));
    }
  }

  /** @param array<string, mixed> $data */
  private function fillSource(Source $source, array $data): void
  {
    if (array_key_exists('label', $data)) {
      $source->setLabel(self::text($data['label'], 'label', self::MAX_LABEL_LENGTH, required: true));
    }
    if (array_key_exists('url', $data)) {
      $url = self::text($data['url'], 'url', self::MAX_URL_LENGTH, required: true);
      // {{variables}} of an environment may stand for any part, the scheme included.
      if (preg_match('#^(https?://\S+|\{\{[^}]+\}\}\S*)$#i', $url) !== 1) {
        throw ApiException::invalid('url');
      }
      $source->setUrl($url);
    }
    if (array_key_exists('type', $data)) {
      $type = is_string($data['type']) ? SourceType::tryFrom(strtoupper(trim($data['type']))) : null;
      $source->setTypeCode(($type ?? throw ApiException::invalid('type'))->value);
    }
    if (array_key_exists('method', $data)) {
      $method = is_string($data['method']) ? strtoupper(trim($data['method'])) : null;
      $source->setMethod(in_array($method, self::METHODS, true) ? $method : throw ApiException::invalid('method'));
    }
    if (array_key_exists('folder_id', $data)) {
      // Through its collection, which the filter lets through; Source::validateFolder() keeps it in the source's own.
      $source->setFolder($data['folder_id'] === null ? null : $this->reader->entity(SourceFolder::class, $data['folder_id'], 'folder'));
    }
    if (array_key_exists('headers', $data)) {
      $headers = self::object($data['headers'], 'headers');
      foreach ($headers ?? [] as $name => $value) {
        if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', (string) $name) !== 1 || !is_scalar($value) || preg_match('/[\r\n]/', (string) $value) === 1) {
          throw ApiException::invalid('headers');
        }
      }
      $source->setHeaders(self::encode($headers === null ? null : array_map('strval', $headers), 'headers'));
    }
    foreach (['cookies' => $source->setCookies(...), 'query' => $source->setQuery(...)] as $field => $set) {
      if (array_key_exists($field, $data)) {
        $set(self::encode(self::object($data[$field], $field), $field));
      }
    }
    if (array_key_exists('options', $data)) {
      $options = self::object($data['options'], 'options');
      // Refused at capture time anyway, see SnapshotBuilder; extra is the server's.
      if ($options !== null && (array_key_exists('proxy', $options) || array_key_exists('extra', $options))) {
        throw ApiException::invalid('options');
      }
      $source->setOptions(self::encode($options, 'options'));
    }
    if (array_key_exists('body', $data)) {
      $body = $data['body'];
      $body = match (true) {
        $body === null, $body === '' => null,
        is_string($body) => $body,
        is_array($body) => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        default => throw ApiException::invalid('body'),
      };
      if ($body !== null && strlen($body) > self::MAX_REQUEST_LENGTH) {
        throw ApiException::invalid('body');
      }
      $source->setBody($body);
    }
    if (array_key_exists('comparison_rules', $data)) {
      $source->setComparisonRulesText(self::text($data['comparison_rules'], 'comparison_rules', self::MAX_TEXT_LENGTH));
    }
    if (array_key_exists('response_schema', $data)) {
      $schema = $data['response_schema'];
      $source->setResponseSchema(match (true) {
        $schema === null => null,
        is_array($schema) => json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        is_string($schema) && strlen($schema) <= self::MAX_REQUEST_LENGTH => $schema,
        default => throw ApiException::invalid('response_schema'),
      });
    }
  }

  /** @param array<string, mixed> $data */
  private function fillSchedule(User $user, CaptureSchedule $schedule, array $data): void
  {
    if (array_key_exists('name', $data)) {
      $schedule->setName(self::text($data['name'], 'name', self::MAX_NAME_LENGTH, required: true));
    }
    if (array_key_exists('target_type', $data)) {
      $type = in_array($data['target_type'], CaptureSchedule::TARGETS, true) ? $data['target_type'] : throw ApiException::invalid('target_type');
      $schedule->setTargetType($type);
      $id = $data['target_id'];
      match ($type) {
        CaptureSchedule::TARGET_COLLECTION => $schedule->setSourceGroup($this->reader->findCollection($id)),
        CaptureSchedule::TARGET_SOURCE => $schedule->setSource($this->reader->findSource($id)),
        CaptureSchedule::TARGET_JOURNEY => $schedule->setWebJourney($this->reader->entity(WebJourney::class, $id, 'journey')),
        CaptureSchedule::TARGET_SCENARIO => $schedule->setScenario($this->reader->entity(Scenario::class, $id, 'scenario')),
      };
      if ($schedule->isTestTarget() && !array_key_exists('comparison_mode', $data)) {
        $schedule->setComparisonMode(CaptureSchedule::COMPARE_NONE);
      }
    }
    if (array_key_exists('cron_expression', $data)) {
      $schedule->setCronExpression(self::text($data['cron_expression'], 'cron_expression', 100, required: true));
    }
    if (array_key_exists('timezone', $data)) {
      $schedule->setTimezone(self::text($data['timezone'], 'timezone', 64, required: true));
    }
    if (array_key_exists('enabled', $data)) {
      $schedule->setEnabled(self::bool($data['enabled'], 'enabled'));
    }
    foreach (['environment' => $schedule->setEnvironment(...), 'compared_environment' => $schedule->setComparedEnvironment(...)] as $field => $set) {
      if (array_key_exists($field, $data)) {
        $set($data[$field] === null || $data[$field] === '' ? null : $this->reader->findEnvironment($user, $data[$field], $field));
      }
    }
    if (array_key_exists('comparison_mode', $data)) {
      $modes = [CaptureSchedule::COMPARE_NONE, CaptureSchedule::COMPARE_PREVIOUS, CaptureSchedule::COMPARE_REFERENCE, CaptureSchedule::COMPARE_SOURCE, CaptureSchedule::COMPARE_ENVIRONMENT];
      $schedule->setComparisonMode(in_array($data['comparison_mode'], $modes, true) ? $data['comparison_mode'] : throw ApiException::invalid('comparison_mode'));
    }
    if (array_key_exists('reference_id', $data)) {
      // A capture of the source, or a capture collection of the collection: the validator checks it belongs to the target.
      $reference = $data['reference_id'];
      $schedule->setReferenceSnapshot(null)->setReferenceGroupSnapshot(null);
      if ($reference !== null) {
        $schedule->isSourceTarget()
          ? $schedule->setReferenceSnapshot($this->reader->entity(Snapshot::class, $reference, 'reference'))
          : $schedule->setReferenceGroupSnapshot($this->reader->entity(SourceGroupSnapshot::class, $reference, 'reference'));
      }
    }
    if (array_key_exists('compared_source_id', $data)) {
      $schedule->setComparedSource($data['compared_source_id'] === null ? null : $this->reader->findSource($data['compared_source_id']));
    }
    if (array_key_exists('notify', $data)) {
      $notify = [CaptureSchedule::NOTIFY_ALWAYS, CaptureSchedule::NOTIFY_PROBLEMS, CaptureSchedule::NOTIFY_CHANGES, CaptureSchedule::NOTIFY_NEVER];
      $schedule->setNotify(in_array($data['notify'], $notify, true) ? $data['notify'] : throw ApiException::invalid('notify'));
    }
    // The runs use the owner's keys and channels: only theirs can be chosen, as in the admin.
    $owner = $schedule->getOwner() ?? $user;
    if (array_key_exists('channel_ids', $data)) {
      $ids = $this->ids($data['channel_ids'], 'channel_ids', 'notification_channel');
      if (array_diff($ids, array_map('intval', array_keys($this->channels->listFor((int) $owner->getId())))) !== []) {
        throw ApiException::invalid('channel_ids');
      }
      $schedule->setChannelIds($ids);
    }
    $connectors = array_map('intval', array_keys($this->connectors->listFor($owner)));
    if (array_key_exists('ai_connector_id', $data)) {
      $id = $data['ai_connector_id'] === null ? null : $this->reader->id($data['ai_connector_id'], 'ai_connector_id', 'ai_connector');
      if ($id !== null && !in_array($id, $connectors, true)) {
        throw ApiException::invalid('ai_connector_id');
      }
      $schedule->setAiConnectorId($id);
    }
    if (array_key_exists('ai_analysis', $data)) {
      $schedule->setAiAnalysis(self::bool($data['ai_analysis'], 'ai_analysis'));
    }
    if (array_key_exists('ai_mode', $data)) {
      $schedule->setAiMode(in_array($data['ai_mode'], [CaptureSchedule::AI_DIFF, CaptureSchedule::AI_CAPTURES], true) ? $data['ai_mode'] : throw ApiException::invalid('ai_mode'));
    }
    if (array_key_exists('ai_token_limit', $data)) {
      $schedule->setAiTokenLimit($data['ai_token_limit'] === null ? null : ApiReader::positive($data['ai_token_limit'], 'ai_token_limit'));
    }
    if (array_key_exists('checks', $data)) {
      if (!is_array($data['checks']) || !array_is_list($data['checks'])) {
        throw ApiException::invalid('checks');
      }
      $checks = $data['checks'];
      foreach ($checks as $index => $rule) {
        $unknown = is_array($rule) ? array_diff(array_keys($rule), ['kind', 'target', 'path', 'operator', 'value', 'connector']) : ['checks'];
        $connector = is_array($rule) && ($rule['connector'] ?? null) !== null ? $this->reader->id($rule['connector'], 'checks', 'ai_connector') : null;
        if ($unknown !== [] || ($connector !== null && !in_array($connector, $connectors, true))) {
          throw ApiException::invalid('checks');
        }
        if ($connector !== null) {
          $checks[$index]['connector'] = $connector;
        }
      }
      // Validated with the schedule, rule by rule, through CheckRule.
      $schedule->setChecks($checks);
    }
  }

  private function saveSchedule(User $user, CaptureSchedule $schedule): array
  {
    // Its target too: a viewer does not schedule captures of what they only read.
    $schedule->getId() === null ? $this->access?->denyUnlessActionable($schedule) : $this->access?->denyUnlessEditable($schedule);
    $this->validate($schedule);
    $schedule->normalize()->planNextRun();
    $locale = $this->translator instanceof LocaleAwareInterface ? substr($this->translator->getLocale(), 0, 2) : null;
    if ($locale !== null && $locale !== '') {
      $schedule->setAiLocale($locale);
    }

    return $this->save($user, $schedule, fn (): array => $this->normalizer->schedule($schedule), validated: true);
  }

  /** @param \Closure(): array<string, mixed> $result */
  private function save(User $user, object $entity, \Closure $result, bool $validated = false): array
  {
    if (!$validated) {
      $this->validate($entity);
    }
    $this->consume($user);
    $this->entityManager->persist($entity);
    $this->entityManager->flush();

    return $result();
  }

  /** The entity's own constraints, as the admin's forms apply them; their messages in the request's language. */
  private function validate(object $entity): void
  {
    $violations = $this->validator->validate($entity);
    if (count($violations) === 0) {
      return;
    }
    $details = [];
    foreach ($violations as $violation) {
      /** @var ConstraintViolationInterface $violation */
      $details[] = ($violation->getPropertyPath() === '' ? '' : $violation->getPropertyPath().': ').$violation->getMessage();
    }
    throw new ApiException(422, 'validation_failed', 'api.error.validation_failed', details: $details);
  }

  private function consume(User $user): void
  {
    $limit = $this->limiter->create('user-'.$user->getId())->consume();
    if (!$limit->isAccepted()) {
      throw new ApiException(429, 'rate_limited', 'api.error.rate_limited', [
        'seconds' => max(1, $limit->getRetryAfter()->getTimestamp() - time()),
      ]);
    }
  }

  /** @param array<string, mixed> $data */
  private static function known(array $data, array $fields): void
  {
    foreach (array_keys($data) as $key) {
      if (!in_array($key, $fields, true)) {
        throw ApiException::invalid((string) $key);
      }
    }
  }

  /**
   * @param array<string, mixed> $data
   * @param list<string> $fields
   */
  private static function require(array $data, array $fields): void
  {
    foreach ($fields as $field) {
      if (!isset($data[$field]) || $data[$field] === '') {
        throw new ApiException(422, 'missing_parameter', 'api.error.missing_parameter', ['parameter' => $field]);
      }
    }
  }

  private static function text(mixed $value, string $parameter, int $max, bool $required = false): ?string
  {
    if ($value === null || (is_string($value) && trim($value) === '')) {
      return $required ? throw new ApiException(422, 'missing_parameter', 'api.error.missing_parameter', ['parameter' => $parameter]) : null;
    }
    if (!is_string($value) || mb_strlen(trim($value)) > $max) {
      throw ApiException::invalid($parameter);
    }

    return trim($value);
  }

  private static function bool(mixed $value, string $parameter): bool
  {
    return is_bool($value) ? $value : throw ApiException::invalid($parameter);
  }

  /** @return list<int> */
  private function ids(mixed $value, string $parameter, string $table): array
  {
    if ($value === null) {
      return [];
    }
    if (!is_array($value) || !array_is_list($value)) {
      throw ApiException::invalid($parameter);
    }

    return array_values(array_unique(array_map(fn (mixed $id): int => $this->reader->id($id, $parameter, $table), $value)));
  }

  /** @return array<string, mixed>|null a JSON object, or null to clear it */
  private static function object(mixed $value, string $parameter): ?array
  {
    if ($value === null || $value === [] || $value === '') {
      return null;
    }
    if (is_string($value)) {
      try {
        $value = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
      } catch (\JsonException) {
        throw ApiException::invalid($parameter);
      }
    }
    if (!is_array($value) || array_is_list($value)) {
      throw ApiException::invalid($parameter);
    }

    return $value;
  }

  /** @param array<string, mixed>|null $value */
  private static function encode(?array $value, string $parameter): ?string
  {
    if ($value === null) {
      return null;
    }
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || strlen($json) > self::MAX_REQUEST_LENGTH) {
      throw ApiException::invalid($parameter);
    }

    return $json;
  }
}
