<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Entity\SourceGroupSnapshot;
use App\Translation\UserRuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Captures every source of a collection into a collection capture. A source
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
    $snapshots = [];
    $errors = [];
    foreach ($groupSnapshot->getSourceGroup()->getSources() as $source) {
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
        $groupSnapshot->addSnapshot($snapshot);
        $snapshots[] = $snapshot;
      }
    }

    return ['snapshots' => $snapshots, 'errors' => $errors];
  }
}
