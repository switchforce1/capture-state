<?php

declare(strict_types=1);

namespace App\Api;

use App\Builder\SnapshotBuilder;
use App\Builder\SourceGroupCaptureBuilder;
use App\Builder\SourceGroupComparisonBuilder;
use App\Entity\CaptureSchedule;
use App\Entity\Environment;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Environment\EnvironmentComparison;
use App\Organization\CollectionAccess;
use App\Repository\NotificationRepository;
use App\Scheduler\CaptureScheduleLauncher;
use App\Scheduler\LaunchOutcome;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the API and the MCP server do: the same builders as the admin, on what
 * the capture_access filter lets the user reach. Captures call the sources'
 * URLs, so actions are limited per user (limiter.api_action).
 */
final class ApiActions
{
  public function __construct(
    private readonly ApiReader $reader,
    private readonly ApiNormalizer $normalizer,
    private readonly EntityManagerInterface $entityManager,
    private readonly SnapshotBuilder $snapshotBuilder,
    private readonly SourceGroupCaptureBuilder $captureBuilder,
    private readonly SourceGroupComparisonBuilder $comparisonBuilder,
    private readonly CaptureScheduleLauncher $launcher,
    private readonly NotificationRepository $notifications,
    private readonly TranslatorInterface $translator,
    #[Autowire(service: 'limiter.api_action')]
    private readonly RateLimiterFactoryInterface $limiter,
    private readonly ?EnvironmentComparison $environmentComparison = null,
    private readonly ?CollectionAccess $access = null,
  ) {
  }

  /** Captures one source, like Capture in the admin. */
  public function captureSource(User $user, mixed $sourceId, mixed $environment = null): array
  {
    $source = $this->reader->findSource($sourceId);
    // Before the request leaves: a viewer neither captures nor sends the source's request.
    $this->access?->denyUnlessActionable($source);
    $chosen = $this->environment($user, $environment);
    $this->consume($user);
    try {
      $snapshot = $this->snapshotBuilder->buildSnapshot($source, null, $chosen);
    } catch (\RuntimeException $exception) {
      throw new ApiException(422, 'capture_failed', 'api.error.capture_failed', details: [$this->message($exception)]);
    }
    if ($snapshot === null) {
      throw new ApiException(502, 'capture_failed', 'api.error.capture_failed', details: [$this->translator->trans('error.no_snapshot')]);
    }
    $this->entityManager->persist($snapshot);
    $this->entityManager->flush();

    return $this->normalizer->capture($snapshot);
  }

  /** Captures every source of a collection into a new capture collection; failing sources are skipped. */
  public function captureCollection(User $user, mixed $collectionId, mixed $name = null, mixed $environment = null): array
  {
    $group = $this->reader->findCollection($collectionId);
    $this->access?->denyUnlessActionable($group);
    $chosen = $this->environment($user, $environment);
    $name = self::text($name, 'name') ?? sprintf('%s · %s', $group->getName(), (new \DateTimeImmutable())->format('Y-m-d H:i'));
    $this->consume($user);
    $groupSnapshot = (new SourceGroupSnapshot())->setSourceGroup($group)->setName($name)->setEnvironment($chosen);
    ['snapshots' => $snapshots, 'errors' => $errors] = $this->captureBuilder->capture($groupSnapshot);
    if ($snapshots === []) {
      throw new ApiException(502, 'capture_failed', 'api.error.capture_failed', details: $errors);
    }
    $this->entityManager->persist($groupSnapshot);
    foreach ($snapshots as $snapshot) {
      $this->entityManager->persist($snapshot);
    }
    $this->entityManager->flush();

    return ['collection_capture' => $this->normalizer->collectionCapture($groupSnapshot, withCaptures: true), 'errors' => $errors];
  }

  /**
   * Captures a collection in two environments and compares them source by source,
   * the first one as reference: "staging against prod" in one call.
   */
  public function compareEnvironments(User $user, mixed $collectionId, mixed $first, mixed $second, mixed $reason = null): array
  {
    $group = $this->reader->findCollection($collectionId);
    $this->access?->denyUnlessActionable($group);
    $firstEnvironment = $this->environment($user, $first, 'first') ?? throw ApiException::invalid('first');
    $secondEnvironment = $this->environment($user, $second, 'second') ?? throw ApiException::invalid('second');
    if ($firstEnvironment === $secondEnvironment) {
      throw ApiException::invalid('second');
    }
    $reason = self::text($reason, 'reason') ?? (string) $group->getName();
    $this->consume($user);
    try {
      $result = ($this->environmentComparison ?? throw new \LogicException('No environment comparison.'))->compare($group, $firstEnvironment, $secondEnvironment, $reason);
    } catch (\RuntimeException $exception) {
      throw new ApiException(422, 'capture_failed', 'api.error.capture_failed', details: [$this->message($exception)]);
    }
    if ($result['comparison'] === null) {
      throw new ApiException(502, 'capture_failed', 'api.error.capture_failed', details: $result['errors']);
    }

    return [
      'collection_comparison' => $this->normalizer->collectionComparison($result['comparison']),
      'compared' => $result['compared'],
      'failed' => $result['failed'],
      'errors' => $result['errors'],
    ];
  }

  /** Compares two captures, the first being the reference. */
  public function compareCaptures(User $user, mixed $captureId1, mixed $captureId2, mixed $reason = null): array
  {
    $snapshot1 = $this->reader->findCapture($captureId1);
    $snapshot2 = $this->reader->findCapture($captureId2);
    $reason = self::text($reason, 'reason') ?? 'API';
    $this->consume($user);
    $comparison = $this->comparisonBuilder->buildComparison($snapshot1, $snapshot2, $reason)
      ?? throw new ApiException(422, 'comparison_failed', 'api.error.comparison_failed');
    $this->entityManager->persist($comparison);
    $this->entityManager->flush();

    return $this->normalizer->comparison($comparison);
  }

  /** Compares two capture collections source by source, like Compare in the admin. */
  public function compareCollectionCaptures(User $user, mixed $groupSnapshotId1, mixed $groupSnapshotId2, mixed $reason = null): array
  {
    $groupSnapshot1 = $this->reader->findCollectionCapture($groupSnapshotId1);
    $groupSnapshot2 = $this->reader->findCollectionCapture($groupSnapshotId2);
    $reason = self::text($reason, 'reason') ?? 'API';
    $this->consume($user);
    $groupComparison = (new SourceGroupComparison())->setReason($reason)
      ->setSourceGroupSnapshot1($groupSnapshot1)->setSourceGroupSnapshot2($groupSnapshot2);
    ['comparisons' => $comparisons, 'failed' => $failed] = $this->comparisonBuilder->buildComparisons($groupComparison);
    $this->entityManager->persist($groupComparison);
    foreach ($comparisons as $comparison) {
      $this->entityManager->persist($comparison);
    }
    $this->entityManager->flush();

    return [
      'collection_comparison' => $this->normalizer->collectionComparison($groupComparison),
      'comparisons' => array_map(fn ($comparison): array => $this->normalizer->comparison($comparison), $comparisons),
      'failed' => $failed,
    ];
  }

  /** Queues a run of a schedule, like Run now: the worker runs it. */
  public function runSchedule(User $user, mixed $scheduleId): array
  {
    $schedule = $this->reader->findSchedule($scheduleId);
    $this->access?->denyUnlessActionable($schedule);
    $this->consume($user);

    [$outcome, $run] = $this->launcher->launchRun($schedule, manual: true);

    return match ($outcome) {
      // The run's id, to follow it with GET /runs/{id}.
      LaunchOutcome::Queued => ['status' => CaptureSchedule::STATUS_QUEUED, 'run' => $this->reader->run($run->getId()), 'schedule' => $this->reader->schedule($schedule->getId())],
      LaunchOutcome::AlreadyActive => throw new ApiException(409, 'schedule_already_active', 'flash.schedule_already_active', ['name' => $schedule->getName()]),
      LaunchOutcome::LimitReached => throw new ApiException(429, 'schedule_limit_reached', 'flash.schedule_limit_reached', [
        'name' => $schedule->getName(),
        'max' => CaptureSchedule::MAX_RUNS_PER_HOUR,
      ]),
    };
  }

  public function markNotification(User $user, mixed $id, mixed $read = true): array
  {
    $id = $this->reader->id($id, 'id', 'notification');
    $read = is_bool($read) ? $read : (filter_var($read, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? throw ApiException::invalid('read'));
    if (!$this->notifications->markRead((int) $user->getId(), $id, $read)) {
      throw ApiException::notFound('notification');
    }

    return ['id' => $this->notifications->uuid($id), 'read' => $read, 'unread_notifications' => $this->notifications->countUnread((int) $user->getId())];
  }

  /** @return array{marked: int} */
  public function markAllNotificationsRead(User $user): array
  {
    return ['marked' => $this->notifications->markAllRead((int) $user->getId())];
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

  private function message(\Throwable $exception): string
  {
    return $exception instanceof TranslatableInterface ? $exception->trans($this->translator) : $exception->getMessage();
  }

  /** An environment the user sees, by id or name; null when none is asked, for the collection's default one. */
  private function environment(User $user, mixed $value, string $parameter = 'environment'): ?Environment
  {
    return $value === null || $value === '' ? null : $this->reader->findEnvironment($user, $value, $parameter);
  }

  private static function text(mixed $value, string $parameter): ?string
  {
    if ($value === null || $value === '') {
      return null;
    }
    if (!is_string($value) || mb_strlen(trim($value)) > 255) {
      throw ApiException::invalid($parameter);
    }

    return trim($value) === '' ? null : trim($value);
  }
}
