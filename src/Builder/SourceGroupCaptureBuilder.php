<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Environment;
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
   * @param iterable<Source>|null $sources those of the collection to capture, every one the user sees by default
   *
   * @return array{snapshots: list<Snapshot>, errors: list<string>}
   */
  public function capture(SourceGroupSnapshot $groupSnapshot, ?iterable $sources = null): array
  {
    // In the environment chosen for it, else the collection's default one.
    $group = $groupSnapshot->getSourceGroup();
    $groupSnapshot->setEnvironment($groupSnapshot->getEnvironment() ?? $group->getDefaultEnvironment());
    $result = $this->captureSources($sources ?? $group->getSources(), $groupSnapshot->getEnvironment());
    foreach ($result['snapshots'] as $snapshot) {
      $groupSnapshot->addSnapshot($snapshot);
    }

    return $result;
  }

  /**
   * @param iterable<Source> $sources
   * @param Environment|null $environment for every source; null for the default one of each source's collection
   *
   * @return array{snapshots: list<Snapshot>, errors: list<string>}
   */
  public function captureSources(iterable $sources, ?Environment $environment = null): array
  {
    $snapshots = [];
    $errors = [];
    foreach ($sources as $source) {
      try {
        $snapshot = $this->snapshotBuilder->buildSnapshot($source, null, $environment);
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
