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
 * Matches the snapshots of two capture collections by source and builds one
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
      $comparison = $this->buildComparison($snapshot1, $snapshot2, (string) $sourceGroupComparison->getReason());
      if ($comparison === null) {
        ++$failed;
      } else {
        $comparisons[] = $comparison;
      }
    }

    return ['comparisons' => $comparisons, 'failed' => $failed];
  }

  /** Compares two captures, of one source or of two; null when a capture is unreadable. */
  public function buildComparison(Snapshot $snapshot1, Snapshot $snapshot2, string $reason): ?Comparison
  {
    $source = $snapshot1->getSource();
    $otherSource = $snapshot2->getSource();
    $label = $otherSource === $source ? $source->getLabel() : $source->getLabel().' / '.$otherSource->getLabel();
    $comparison = $this->comparisonFactory->create($snapshot1, $snapshot2);
    $comparison
      ->setSource($source)
      ->setReason(mb_substr(sprintf(
        '%s : %s => {%s} VS {%s} at %s',
        $reason,
        $label,
        DateTimeFormatter::format($snapshot1->getCreatedAt()),
        DateTimeFormatter::format($snapshot2->getCreatedAt()),
        DateTimeFormatter::format(new \DateTimeImmutable()),
      ), 0, 255));

    try {
      $this->comparisonBuilder->refreshComparisonData($comparison);
    } catch (\JsonException) {
      return null;
    }

    return $comparison;
  }
}
