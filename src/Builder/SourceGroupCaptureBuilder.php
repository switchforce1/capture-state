<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroupSnapshot;
use App\Translation\UserRuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Captures every source of a collection into a capture collection, or one source alone. A source
 * that fails is skipped and its error kept, so one broken endpoint does not
 * stop a scheduled run. The caller persists the snapshots.
 */
class SourceGroupCaptureBuilder
{
  public function __construct(
    private readonly SnapshotBuilder $snapshotBuilder,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /**
   * @return array{snapshots: list<Snapshot>, errors: list<string>}
   */
  public function capture(SourceGroupSnapshot $groupSnapshot): array
  {
    $result = $this->captureSources($groupSnapshot->getSourceGroup()->getSources());
    foreach ($result['snapshots'] as $snapshot) {
      $groupSnapshot->addSnapshot($snapshot);
    }

    return $result;
  }

  /**
   * @param iterable<Source> $sources
   *
   * @return array{snapshots: list<Snapshot>, errors: list<string>}
   */
  public function captureSources(iterable $sources): array
  {
    $snapshots = [];
    $errors = [];
    foreach ($sources as $source) {
      try {
        $snapshot = $this->snapshotBuilder->buildSnapshot($source);
      } catch (UserRuntimeException $exception) {
        $errors[] = $exception->trans($this->translator);
        continue;
      } catch (\Exception $exception) {
        $errors[] = sprintf('%s: %s', $source->getLabel(), $exception->getMessage());
        continue;
      }
      if ($snapshot !== null) {
        $snapshots[] = $snapshot;
      }
    }

    return ['snapshots' => $snapshots, 'errors' => $errors];
  }
}
