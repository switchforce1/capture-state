<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Availability of the sources and collections over the last days: the share of their
 * captures whose response was a success or a redirection (Snapshot::isAvailable()),
 * with the average response time. Through the ORM, so the capture_access filter limits
 * it to what the user can see, and Workspace to the current organization and environment. A capture that got no response at all is not recorded,
 * so it does not count here.
 */
final class AvailabilityBuilder
{
  public const int DAYS = 7;
  public const int LIMIT = 5;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ?Workspace $workspace = null,
  ) {
  }

  /**
   * @return array{
   *   collections: list<array{uuid: string, name: string, captures: int, available: int, rate: float, average: ?int}>,
   *   sources: list<array{uuid: string, label: string, captures: int, available: int, rate: float, average: ?int}>,
   * } the least available first, LIMIT of each
   */
  public function build(?\DateTimeImmutable $now = null): array
  {
    $since = ($now ?? new \DateTimeImmutable())->modify(sprintf('-%d days', self::DAYS));

    $collections = $this->query($since)
      ->addSelect('collection.uuid AS uuid, collection.name AS name')
      ->join('source.sourceGroup', 'collection')
      ->groupBy('collection.id, collection.name')
      ->getQuery()->getArrayResult();
    $sources = $this->query($since)
      ->addSelect('source.uuid AS uuid, source.label AS label')
      ->groupBy('source.id, source.label')
      ->getQuery()->getArrayResult();

    return [
      'collections' => $this->rank($collections, 'name'),
      'sources' => $this->rank($sources, 'label'),
    ];
  }

  private function query(\DateTimeImmutable $since): QueryBuilder
  {
    $query = $this->entityManager->createQueryBuilder()
      ->select('COUNT(snapshot.id) AS captures')
      ->addSelect('SUM(CASE WHEN snapshot.statusCode < 400 THEN 1 ELSE 0 END) AS available')
      ->addSelect('AVG(snapshot.durationMs) AS average')
      ->from(Snapshot::class, 'snapshot')
      ->join('snapshot.source', 'source')
      ->where('snapshot.createdAt >= :since')->setParameter('since', $since)
      // Captures taken before the status was recorded say nothing about it.
      ->andWhere('snapshot.statusCode IS NOT NULL');

    return $this->workspace?->restrict($query) ?? $query;
  }

  /**
   * @param list<array<string, mixed>> $rows
   *
   * @return list<array<string, mixed>>
   */
  private function rank(array $rows, string $name): array
  {
    $ranked = array_map(static fn (array $row): array => [
      'uuid' => (string) $row['uuid'],
      $name => (string) $row[$name],
      'captures' => (int) $row['captures'],
      'available' => (int) $row['available'],
      'rate' => round((int) $row['available'] * 100 / max(1, (int) $row['captures']), 1),
      'average' => $row['average'] === null ? null : (int) round((float) $row['average']),
    ], $rows);
    usort($ranked, static fn (array $a, array $b): int => [$a['rate'], -$a['captures'], $a[$name]] <=> [$b['rate'], -$b['captures'], $b[$name]]);

    return array_slice($ranked, 0, self::LIMIT);
  }
}
