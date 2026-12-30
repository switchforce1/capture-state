<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Identifier\Uuids;
use App\Repository\CaptureScheduleRunRepository;
use App\Repository\EnvironmentRepository;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the API and the MCP server read. Every query goes through the
 * capture_access filter, so a user only reaches what the admin shows them;
 * notifications are scoped to the user by their repository.
 */
final class ApiReader
{
  public const int DEFAULT_PER_PAGE = 25;
  public const int MAX_PER_PAGE = 100;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ApiNormalizer $normalizer,
    private readonly CaptureScheduleRunRepository $runs,
    private readonly NotificationRepository $notifications,
    private readonly ?UrlGeneratorInterface $urls = null,
    private readonly ?Uuids $uuids = null,
  ) {
  }

  /** @return array<string, mixed> */
  public function me(User $user): array
  {
    return [
      'id' => $user->getUuid(),
      'email' => $user->getUserIdentifier(),
      'unread_notifications' => $this->notifications->countUnread((int) $user->getId()),
    ];
  }

  /**
   * @param array<string, mixed> $params page, per_page, q
   *
   * @return array{data: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int}}
   */
  public function collections(array $params): array
  {
    $query = $this->query(SourceGroup::class, 'g')->orderBy('g.name', 'ASC')->addOrderBy('g.id', 'ASC');
    $this->search($query, 'g.name', $params);

    return $this->paginate($query, $params, fn (SourceGroup $group): array => $this->normalizer->collection($group));
  }

  /**
   * Environments the user owns or that are shared with them: plain variables, and secrets by name only.
   *
   * @param array<string, mixed> $params page, per_page, q
   */
  public function environments(User $user, array $params): array
  {
    $query = $this->environmentRepository()->sharedWith($this->query(Environment::class, 'e'), $user)->orderBy('e.name', 'ASC')->addOrderBy('e.id', 'ASC');
    $this->search($query, 'e.name', $params);

    return $this->paginate($query, $params, $this->normalizer->environment(...));
  }

  /**
   * An environment by UUID (or id), or by name when only one the user sees bears it.
   *
   * @throws ApiException when none matches, or several by that name
   */
  public function findEnvironment(User $user, mixed $value, string $parameter = 'environment'): Environment
  {
    $query = $this->environmentRepository()->sharedWith($this->query(Environment::class, 'e'), $user)->orderBy('e.id', 'ASC')->setMaxResults(2);
    if (Uuids::isValid($value)) {
      $query->andWhere('e.uuid = :environment_uuid')->setParameter('environment_uuid', $value);
    } elseif (is_int($value) || (is_string($value) && ctype_digit($value))) {
      $query->andWhere('e.id = :environment_id')->setParameter('environment_id', (int) $value);
    } elseif (is_string($value) && trim($value) !== '') {
      $query->andWhere('e.name = :environment_name')->setParameter('environment_name', trim($value));
    } else {
      throw ApiException::invalid($parameter);
    }
    $matches = $query->getQuery()->getResult();

    return match (count($matches)) {
      0 => throw ApiException::notFound('environment'),
      1 => $matches[0],
      default => throw new ApiException(422, 'ambiguous_environment', 'api.error.ambiguous_environment', ['name' => trim($value)]),
    };
  }

  /** @return array<string, mixed> */
  public function collection(mixed $id): array
  {
    return $this->normalizer->collection($this->find(SourceGroup::class, $id, 'collection'), withSources: true);
  }

  /** @param array<string, mixed> $params page, per_page, q, collection_id */
  public function sources(array $params): array
  {
    $query = $this->query(Source::class, 's')->orderBy('s.label', 'ASC')->addOrderBy('s.id', 'ASC');
    $this->search($query, 's.label', $params);
    $this->filter($query, 's.sourceGroup', $params, 'collection_id', 'source_group');

    return $this->paginate($query, $params, $this->normalizer->source(...));
  }

  /** @return array<string, mixed> */
  public function source(mixed $id): array
  {
    return $this->normalizer->source($this->find(Source::class, $id, 'source'));
  }

  /** @param array<string, mixed> $params page, per_page, source_id, collection_capture_id */
  public function captures(array $params): array
  {
    $query = $this->query(Snapshot::class, 'c')->orderBy('c.id', 'DESC');
    $this->filter($query, 'c.source', $params, 'source_id', 'source');
    $this->filter($query, 'c.sourceGroupSnapshot', $params, 'collection_capture_id', 'source_group_snapshot');

    return $this->paginate($query, $params, fn (Snapshot $snapshot): array => $this->normalizer->capture($snapshot));
  }

  /** @return array<string, mixed> */
  public function capture(mixed $id, ?int $maxLength = null, int $offset = 0): array
  {
    return $this->normalizer->capture($this->findCapture($id), true, $maxLength, $offset);
  }

  /** @param array<string, mixed> $params page, per_page, collection_id */
  public function collectionCaptures(array $params): array
  {
    $query = $this->query(SourceGroupSnapshot::class, 'gs')->orderBy('gs.id', 'DESC');
    $this->filter($query, 'gs.sourceGroup', $params, 'collection_id', 'source_group');

    return $this->paginate($query, $params, fn (SourceGroupSnapshot $groupSnapshot): array => $this->normalizer->collectionCapture($groupSnapshot));
  }

  /** @return array<string, mixed> */
  public function collectionCapture(mixed $id): array
  {
    return $this->normalizer->collectionCapture($this->findCollectionCapture($id), withCaptures: true);
  }

  /** @param array<string, mixed> $params page, per_page, source_id, capture_id */
  public function comparisons(array $params): array
  {
    $query = $this->query(Comparison::class, 'cmp')->orderBy('cmp.id', 'DESC');
    $this->filter($query, 'cmp.source', $params, 'source_id', 'source');
    if (($captureId = $this->optionalId($params, 'capture_id', 'snapshot')) !== null) {
      $query->andWhere('cmp.snapshot1 = :capture OR cmp.snapshot2 = :capture')->setParameter('capture', $captureId);
    }

    return $this->paginate($query, $params, fn (Comparison $comparison): array => $this->normalizer->comparison($comparison));
  }

  /** @return array<string, mixed> */
  public function comparison(mixed $id, ?int $maxLength = null, int $offset = 0): array
  {
    return $this->normalizer->comparison($this->find(Comparison::class, $id, 'comparison'), true, $maxLength, $offset);
  }

  /** @param array<string, mixed> $params page, per_page, collection_capture_id */
  public function collectionComparisons(array $params): array
  {
    $query = $this->query(SourceGroupComparison::class, 'gc')->orderBy('gc.id', 'DESC');
    if (($groupSnapshotId = $this->optionalId($params, 'collection_capture_id', 'source_group_snapshot')) !== null) {
      $query->andWhere('gc.sourceGroupSnapshot1 = :capture OR gc.sourceGroupSnapshot2 = :capture')->setParameter('capture', $groupSnapshotId);
    }

    return $this->paginate($query, $params, $this->normalizer->collectionComparison(...));
  }

  /** @return array<string, mixed> */
  public function collectionComparison(mixed $id): array
  {
    return $this->normalizer->collectionComparison($this->findCollectionComparison($id));
  }

  /** @param array<string, mixed> $params page, per_page */
  public function schedules(array $params): array
  {
    $query = $this->query(CaptureSchedule::class, 'cs')->orderBy('cs.name', 'ASC')->addOrderBy('cs.id', 'ASC');

    return $this->paginate($query, $params, fn (CaptureSchedule $schedule): array => $this->normalizer->schedule($schedule));
  }

  /** With its 20 latest runs, which are only reached through their schedule. */
  public function schedule(mixed $id): array
  {
    $schedule = $this->findSchedule($id);

    return $this->normalizer->schedule($schedule, $this->runs->latest($schedule));
  }

  /**
   * One run of a schedule, to follow it until it ends. Runs are outside the capture_access filter:
   * reached through their schedule, which the filter must let through.
   */
  public function run(mixed $id): array
  {
    $run = $this->findRun($id);
    $schedule = $run->getSchedule();
    $url = $this->urls?->generate('admin_capture_schedule_detail', ['entityId' => $schedule->getUuid()], UrlGeneratorInterface::ABSOLUTE_URL).'#run-'.$run->getUuid();

    return $this->normalizer->runDetail($run, (string) $url);
  }

  public function findRun(mixed $id): CaptureScheduleRun
  {
    $run = $this->entityManager->getRepository(CaptureScheduleRun::class)->findOneBy(self::criteria($id)) ?? throw ApiException::notFound('run');
    // Its schedule through the filter: a run of a schedule the user does not see does not exist for them.
    $this->findSchedule($run->getSchedule()->getId());

    return $run;
  }

  /** @param array<string, mixed> $params page, per_page, unread_only */
  public function notifications(User $user, array $params): array
  {
    $unreadOnly = filter_var($params['unread_only'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? throw ApiException::invalid('unread_only');
    [$page, $perPage] = self::page($params);
    $userId = (int) $user->getId();

    return [
      'data' => array_map($this->normalizer->notification(...), $this->notifications->list($userId, $perPage, ($page - 1) * $perPage, $unreadOnly)),
      'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $this->notifications->count($userId, $unreadOnly), 'unread' => $this->notifications->countUnread($userId)],
    ];
  }

  public function findSource(mixed $id): Source
  {
    return $this->find(Source::class, $id, 'source');
  }

  public function findCollection(mixed $id): SourceGroup
  {
    return $this->find(SourceGroup::class, $id, 'collection');
  }

  public function findCapture(mixed $id): Snapshot
  {
    return $this->find(Snapshot::class, $id, 'capture');
  }

  public function findCollectionCapture(mixed $id): SourceGroupSnapshot
  {
    return $this->find(SourceGroupSnapshot::class, $id, 'collection_capture');
  }

  public function findCollectionComparison(mixed $id): SourceGroupComparison
  {
    return $this->find(SourceGroupComparison::class, $id, 'collection_comparison');
  }

  public function findSchedule(mixed $id): CaptureSchedule
  {
    return $this->find(CaptureSchedule::class, $id, 'schedule');
  }

  /** A strictly positive integer, given as a number or as digits. */
  public static function positive(mixed $value, string $parameter): int
  {
    if (is_int($value) && $value > 0) {
      return $value;
    }
    if (is_string($value) && preg_match('/^[1-9]\d{0,17}$/D', $value) === 1) {
      return (int) $value;
    }

    throw ApiException::invalid($parameter);
  }

  /** @param array<string, mixed> $params */
  public static function optionalPositive(array $params, string $parameter): ?int
  {
    $value = $params[$parameter] ?? null;

    return $value === null || $value === '' ? null : self::positive($value, $parameter);
  }

  /**
   * The id behind a UUID given by the client, 0 when nothing has it: like an unknown id, it finds nothing.
   * The ids themselves, which the API returned before, are still accepted.
   */
  public function id(mixed $value, string $parameter, string $table): int
  {
    return Uuids::isValid($value) ? ($this->uuids?->id($table, $value) ?? 0) : self::positive($value, $parameter);
  }

  /**
   * @param array<string, mixed> $params
   *
   * @return array{int, int}
   */
  private static function page(array $params): array
  {
    $page = isset($params['page']) && $params['page'] !== '' ? self::positive($params['page'], 'page') : 1;
    $perPage = isset($params['per_page']) && $params['per_page'] !== '' ? self::positive($params['per_page'], 'per_page') : self::DEFAULT_PER_PAGE;
    if ($perPage > self::MAX_PER_PAGE) {
      throw ApiException::invalid('per_page');
    }

    return [$page, $perPage];
  }

  /**
   * @template T of object
   *
   * @param class-string<T> $class
   *
   * @return T
   */
  /**
   * One entity by id through the capture_access filter, for the writes of ApiWriter.
   *
   * @template T of object
   *
   * @param class-string<T> $class
   *
   * @return T
   */
  public function entity(string $class, mixed $id, string $resource): object
  {
    return $this->find($class, $id, $resource);
  }

  private function find(string $class, mixed $id, string $resource): object
  {
    // A query, unlike find(), always goes through the capture_access filter.
    return $this->entityManager->getRepository($class)->findOneBy(self::criteria($id))
      ?? throw ApiException::notFound($resource);
  }

  /** @return array{uuid: string}|array{id: int} what a client names an entity by, see id() */
  private static function criteria(mixed $id): array
  {
    return Uuids::isValid($id) ? ['uuid' => $id] : ['id' => self::positive($id, 'id')];
  }

  /** @param array<string, mixed> $params */
  private function optionalId(array $params, string $parameter, string $table): ?int
  {
    $value = $params[$parameter] ?? null;

    return $value === null || $value === '' ? null : $this->id($value, $parameter, $table);
  }

  private function query(string $class, string $alias): QueryBuilder
  {
    return $this->entityManager->createQueryBuilder()->select($alias)->from($class, $alias);
  }

  /** @param array<string, mixed> $params */
  private function search(QueryBuilder $query, string $field, array $params): void
  {
    $search = $params['q'] ?? null;
    if ($search === null || $search === '') {
      return;
    }
    if (!is_string($search) || mb_strlen($search) > 200) {
      throw ApiException::invalid('q');
    }
    $query->andWhere("LOWER($field) LIKE :search")
      ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%');
  }

  /** @param array<string, mixed> $params */
  private function filter(QueryBuilder $query, string $field, array $params, string $parameter, string $table): void
  {
    if (($id = $this->optionalId($params, $parameter, $table)) !== null) {
      $placeholder = str_replace('.', '_', $field);
      $query->andWhere("$field = :$placeholder")->setParameter($placeholder, $id);
    }
  }

  /**
   * @param array<string, mixed> $params
   *
   * @return array{data: list<array<string, mixed>>, meta: array{page: int, per_page: int, total: int}}
   */
  private function paginate(QueryBuilder $query, array $params, callable $normalize): array
  {
    [$page, $perPage] = self::page($params);
    $alias = $query->getRootAliases()[0];
    $total = (int) (clone $query)->select("COUNT($alias.id)")->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
    $items = $query->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage)->getQuery()->getResult();

    return [
      'data' => array_values(array_map($normalize, $items)),
      'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
    ];
  }

  private function environmentRepository(): EnvironmentRepository
  {
    $repository = $this->entityManager->getRepository(Environment::class);
    \assert($repository instanceof EnvironmentRepository);

    return $repository;
  }
}
