<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupSnapshot;
use App\Formatter\DateTimeFormatter;
use App\Repository\SnapshotRepository;
use App\Repository\SourceGroupSnapshotRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Lists and labels the captures a schedule can be compared with: collection
 * captures for a collection, captures of the source for a single source.
 */
final class ReferenceCaptureLister
{
  /** Older captures are not offered, except the one already chosen. */
  public const LIMIT = 200;

  public function __construct(
    private readonly SnapshotRepository $snapshots,
    private readonly SourceGroupSnapshotRepository $groupSnapshots,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /** @return list<array{value: string, label: string}> Newest first. */
  public function options(SourceGroup|Source $target, ?int $id = null): array
  {
    $limit = $id === null ? self::LIMIT : 1;
    $rows = $target instanceof Source
      ? $this->snapshots->listReferences($target, $limit, $id)
      : $this->groupSnapshots->listReferences($target, $limit, $id);

    return array_map(fn (array $row): array => [
      'value' => $row['uuid'],
      'label' => $target instanceof Source ? $this->snapshotLabel($row) : $this->groupLabel($row),
    ], $rows);
  }

  public function label(SourceGroupSnapshot|Snapshot $capture): string
  {
    $target = $capture instanceof Snapshot ? $capture->getSource() : $capture->getSourceGroup();

    return $this->options($target, $capture->getId())[0]['label'] ?? '#'.$capture->getId();
  }

  /** @param array{id: int, uuid: string, createdAt: \DateTimeInterface, groupName: ?string} $row */
  private function snapshotLabel(array $row): string
  {
    return implode(' · ', array_filter([
      '#'.$row['id'],
      DateTimeFormatter::format($row['createdAt']),
      $row['groupName'],
    ]));
  }

  /** @param array{id: int, uuid: string, name: ?string, createdAt: \DateTimeInterface, total: int} $row */
  private function groupLabel(array $row): string
  {
    return implode(' · ', array_filter([
      '#'.$row['id'],
      DateTimeFormatter::format($row['createdAt']),
      $row['name'],
      $this->translator->trans('schedule.summary_captures', ['count' => $row['total']]),
    ]));
  }
}
