<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Entity\Source;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The timeline of a source's latest captures, for its detail page: response time,
 * HTTP status and the captures whose content changed, placed on an SVG chart drawn by
 * templates/admin/source/_timeline.html.twig. Through the ORM, so the capture_access
 * filter applies.
 */
final class SourceTimelineBuilder
{
  public const int LIMIT = 100;
  public const int WIDTH = 800;
  public const int HEIGHT = 200;
  /** Room for the axis labels, left, and above and below the chart. */
  public const int LEFT = 48;
  public const int TOP = 10;
  public const int BOTTOM = 24;

  public function __construct(private readonly EntityManagerInterface $entityManager)
  {
  }

  /**
   * @return array{
   *   points: list<array{uuid: string, at: \DateTimeImmutable, status: ?int, duration: ?int, size: ?int, changed: bool, environment: ?string, x: float, y: ?float, tone: string}>,
   *   line: string, max: int, ticks: list<array{value: int, y: float}>,
   *   stats: array{captures: int, available: int, rate: ?float, average: ?int, p95: ?int, last_size: ?int, changes: int},
   * }|null null without captures
   */
  public function build(Source $source): ?array
  {
    /** @var list<Snapshot> $snapshots */
    $snapshots = array_reverse($this->entityManager->createQueryBuilder()
      ->select('snapshot')->from(Snapshot::class, 'snapshot')
      ->where('snapshot.source = :source')->setParameter('source', $source)
      ->orderBy('snapshot.id', 'DESC')
      ->setMaxResults(self::LIMIT)
      ->getQuery()->getResult());
    if ($snapshots === []) {
      return null;
    }

    // A change of content against the capture before in the same environment, like the deduplication.
    $previous = [];
    $points = [];
    foreach ($snapshots as $snapshot) {
      $environment = $snapshot->getEnvironmentName();
      $hash = $snapshot->getContentHash();
      $key = $environment ?? '';
      $changed = $hash !== null && array_key_exists($key, $previous) && $previous[$key] !== null && $previous[$key] !== $hash;
      $previous[$key] = $hash;
      $points[] = [
        'uuid' => $snapshot->getUuid(),
        'at' => \DateTimeImmutable::createFromInterface($snapshot->getCreatedAt()),
        'status' => $snapshot->getStatusCode(),
        'duration' => $snapshot->getDurationMs(),
        'size' => $snapshot->getSize(),
        'changed' => $changed,
        'environment' => $environment,
      ];
    }

    $durations = array_values(array_filter(array_column($points, 'duration'), static fn (?int $value): bool => $value !== null));
    $max = self::niceMax($durations === [] ? 0 : max($durations));
    $first = $points[0]['at']->getTimestamp();
    $span = max(1, end($points)['at']->getTimestamp() - $first);
    $plotWidth = self::WIDTH - self::LEFT - 10;
    $plotHeight = self::HEIGHT - self::TOP - self::BOTTOM;
    $line = [];
    foreach ($points as $i => $point) {
      $x = count($points) === 1 ? self::LEFT + $plotWidth / 2 : self::LEFT + ($point['at']->getTimestamp() - $first) / $span * $plotWidth;
      $y = $point['duration'] === null ? null : self::TOP + $plotHeight - $point['duration'] / $max * $plotHeight;
      $points[$i] += ['x' => round($x, 1), 'y' => $y === null ? null : round($y, 1), 'tone' => self::tone($point['status'])];
      if ($y !== null) {
        $line[] = round($x, 1).','.round($y, 1);
      }
    }
    $ticks = [];
    foreach ([0, 0.5, 1] as $share) {
      $ticks[] = ['value' => (int) round($max * $share), 'y' => round(self::TOP + $plotHeight - $share * $plotHeight, 1)];
    }

    $withStatus = array_values(array_filter($points, static fn (array $point): bool => $point['status'] !== null));
    $available = count(array_filter($withStatus, static fn (array $point): bool => $point['status'] < 400));
    sort($durations);

    return [
      'points' => $points,
      'line' => implode(' ', $line),
      'max' => $max,
      'ticks' => $ticks,
      'stats' => [
        'captures' => count($points),
        'available' => $available,
        'rate' => $withStatus === [] ? null : round($available * 100 / count($withStatus), 1),
        'average' => $durations === [] ? null : (int) round(array_sum($durations) / count($durations)),
        'p95' => $durations === [] ? null : $durations[(int) ceil(0.95 * count($durations)) - 1],
        'last_size' => end($points)['size'],
        'changes' => count(array_filter($points, static fn (array $point): bool => $point['changed'])),
      ],
    ];
  }

  /** The class of a point: success, redirection, client or server error, or no status. */
  private static function tone(?int $status): string
  {
    return match (true) {
      $status === null => 'none',
      $status >= 500 => 'error',
      $status >= 400 => 'warning',
      $status >= 300 => 'info',
      default => 'success',
    };
  }

  /** A round top for the axis, above the largest value: 1, 2 or 5 times a power of ten. */
  private static function niceMax(int $value): int
  {
    if ($value <= 0) {
      return 100;
    }
    $power = 10 ** (int) floor(log10($value));
    foreach ([1, 2, 5, 10] as $step) {
      if ($step * $power >= $value) {
        return $step * $power;
      }
    }

    return 10 * $power;
  }
}
