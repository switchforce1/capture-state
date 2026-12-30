<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Workspace\Workspace;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Figures of the admin home page. Every entity query goes through the ORM, so
 * the capture_access filter limits them to what the user can see, and
 * Workspace to the current organization and environment; the AI
 * analyses (no entity) are counted only for the comparisons it lets through.
 */
final class DashboardStatsBuilder
{
  public const int ACTIVITY_DAYS = 14;
  public const int TREND_DAYS = 7;
  public const int TOP_SOURCE_DAYS = 30;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ?Workspace $workspace = null,
  ) {
  }

  /**
   * @return array{
   *   totals: array{sources: int, snapshots: int, comparisons: int, analyses: int},
   *   week: array{sources: int, snapshots: int, comparisons: int, analyses: int},
   *   activity: list<array{date: \DateTimeImmutable, snapshots: int, comparisons: int}>,
   *   activityMax: int,
   *   topSources: list<array{uuid: string, label: string, count: int}>,
   * }
   */
  public function build(?\DateTimeImmutable $now = null): array
  {
    $now ??= new \DateTimeImmutable();
    $today = $now->setTime(0, 0);
    $weekStart = $today->modify(sprintf('-%d days', self::TREND_DAYS - 1));
    $activityStart = $today->modify(sprintf('-%d days', self::ACTIVITY_DAYS - 1));

    $analyses = $this->analysisDates();
    $activity = $this->activity($activityStart, $today);

    return [
      'totals' => [
        'sources' => $this->count(Source::class),
        'snapshots' => $this->count(Snapshot::class),
        'comparisons' => $this->count(Comparison::class),
        'analyses' => count($analyses),
      ],
      'week' => [
        'sources' => $this->count(Source::class, $weekStart),
        'snapshots' => $this->count(Snapshot::class, $weekStart),
        'comparisons' => $this->count(Comparison::class, $weekStart),
        'analyses' => count(array_filter($analyses, static fn (\DateTimeImmutable $date): bool => $date >= $weekStart)),
      ],
      'activity' => $activity,
      'activityMax' => max([0, ...array_map(static fn (array $day): int => max($day['snapshots'], $day['comparisons']), $activity)]),
      'topSources' => $this->topSources($today->modify(sprintf('-%d days', self::TOP_SOURCE_DAYS - 1))),
    ];
  }

  /** @param class-string $class */
  private function query(string $class, string $alias): QueryBuilder
  {
    $query = $this->entityManager->createQueryBuilder()->from($class, $alias);

    return $this->workspace?->restrict($query) ?? $query;
  }

  /** @param class-string $class */
  private function count(string $class, ?\DateTimeImmutable $since = null): int
  {
    $query = $this->query($class, 'e')->select('COUNT(e.id)');
    if ($since !== null) {
      $query->andWhere('e.createdAt >= :since')->setParameter('since', $since);
    }

    return (int) $query->getQuery()->getSingleScalarResult();
  }

  /** @return list<array{date: \DateTimeImmutable, snapshots: int, comparisons: int}> one entry per day, oldest first */
  private function activity(\DateTimeImmutable $start, \DateTimeImmutable $today): array
  {
    $days = [];
    for ($day = $start; $day <= $today; $day = $day->modify('+1 day')) {
      $days[$day->format('Y-m-d')] = ['date' => $day, 'snapshots' => 0, 'comparisons' => 0];
    }
    foreach ([Snapshot::class => 'snapshots', Comparison::class => 'comparisons'] as $class => $series) {
      $dates = $this->query($class, 'e')
        ->select('e.createdAt')
        ->andWhere('e.createdAt >= :since')->setParameter('since', $start)
        ->getQuery()->getSingleColumnResult();
      foreach ($dates as $date) {
        // Scalar results come back as database strings.
        $key = ($date instanceof \DateTimeInterface ? $date : new \DateTimeImmutable((string) $date))->format('Y-m-d');
        if (isset($days[$key])) {
          ++$days[$key][$series];
        }
      }
    }

    return array_values($days);
  }

  /** @return list<array{uuid: string, label: string, count: int}> the sources captured most often over the period */
  private function topSources(\DateTimeImmutable $since): array
  {
    $rows = $this->query(Snapshot::class, 'snapshot')
      ->select('source.uuid AS uuid, source.label AS label, COUNT(snapshot.id) AS count')
      ->join('snapshot.source', 'source')
      ->andWhere('snapshot.createdAt >= :since')->setParameter('since', $since)
      ->groupBy('source.uuid, source.label')
      ->orderBy('count', 'DESC')->addOrderBy('source.label', 'ASC')
      ->setMaxResults(5)
      ->getQuery()->getArrayResult();

    return array_map(static fn (array $row): array => [
      'uuid' => (string) $row['uuid'], 'label' => (string) $row['label'], 'count' => (int) $row['count'],
    ], $rows);
  }

  /** @return list<\DateTimeImmutable> dates of the AI analyses of the comparisons the user can see */
  private function analysisDates(): array
  {
    $db = $this->entityManager->getConnection();
    $commented = $db->fetchFirstColumn('SELECT DISTINCT comparison_id FROM ai_comparison_analysis');
    if ($commented === []) {
      return [];
    }
    $visible = $this->query(Comparison::class, 'c')
      ->select('c.id')
      ->andWhere('c.id IN (:ids)')->setParameter('ids', array_map('intval', $commented))
      ->getQuery()->getSingleColumnResult();
    if ($visible === []) {
      return [];
    }

    return array_map(
      static fn (string $date): \DateTimeImmutable => new \DateTimeImmutable($date),
      $db->fetchFirstColumn(
        'SELECT created_at FROM ai_comparison_analysis WHERE comparison_id IN (?)',
        [array_map('intval', $visible)],
        [ArrayParameterType::INTEGER],
      ),
    );
  }
}
