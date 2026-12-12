<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\SourceGroupComparison;
use App\Factory\ComparisonFactory;
use App\Formatter\DateTimeFormatter;
use App\Formatter\SourceGroupSnapshotFormatter;

/**
 * Matches the snapshots of two collection captures by source and builds one
 * comparison per source present on both sides. The caller persists them.
 */
class SourceGroupComparisonBuilder
{
  public function __construct(
    private readonly ComparisonBuilder $comparisonBuilder,
    private readonly SourceGroupSnapshotFormatter $sourceGroupSnapshotFormatter,
    private readonly ComparisonFactory $comparisonFactory,
  ) {
  }

  /**
   * @return array{comparisons: list<Comparison>, failed: int}
   */
  public function buildComparisons(SourceGroupComparison $sourceGroupComparison): array
  {
    $snapshots1 = $this->sourceGroupSnapshotFormatter->getFormattedSourceSnapshots($sourceGroupComparison->getSourceGroupSnapshot1());
    $snapshots2 = $this->sourceGroupSnapshotFormatter->getFormattedSourceSnapshots($sourceGroupComparison->getSourceGroupSnapshot2());

    $comparisons = [];
    $failed = 0;
    foreach ($snapshots1 as $sourceId => $snapshot1) {
      $snapshot2 = $snapshots2[$sourceId] ?? null;
      if (!$snapshot1 instanceof Snapshot || !$snapshot2 instanceof Snapshot) {
        continue;
      }
      $source = $snapshot1->getSource();

      $reason = sprintf(
        '%s : %s => {%s} VS {%s} at %s',
        $sourceGroupComparison->getReason(),
        $source->getLabel(),
        DateTimeFormatter::format($snapshot1->getCreatedAt()),
        DateTimeFormatter::format($snapshot2->getCreatedAt()),
        DateTimeFormatter::format(new \DateTimeImmutable()),
      );
      $comparison = $this->comparisonFactory->create($snapshot1, $snapshot2);
      $comparison
        ->setSource($source)
        ->setReason($reason);

      try {
        $this->comparisonBuilder->refreshComparisonData($comparison);
        $comparisons[] = $comparison;
      } catch (\JsonException) {
        ++$failed;
      }
    }

    return ['comparisons' => $comparisons, 'failed' => $failed];
  }
}
