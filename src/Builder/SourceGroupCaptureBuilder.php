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
   * @return array{snapshots: list<Snapshot>, errors: list<string>}
   */
  public function capture(SourceGroupSnapshot $groupSnapshot): array
  {
    // In the environment chosen for it, else the collection's default one.
    $group = $groupSnapshot->getSourceGroup();
    $groupSnapshot->setEnvironment($groupSnapshot->getEnvironment() ?? $group->getDefaultEnvironment());
    $result = $this->captureSources($group->getSources(), $groupSnapshot->getEnvironment());
    foreach ($result['snapshots'] as $snapshot) {
      $groupSnapshot->addSnapshot($snapshot);
    }

    return $result;
  }

  /**
   * @param iterable<Source> $sources
   * @param Environment|null $environment for the sources of its collection; null for their default one
   *
   * @return array{snapshots: list<Snapshot>, errors: list<string>}
   */
  public function captureSources(iterable $sources, ?Environment $environment = null): array
  {
    $snapshots = [];
    $errors = [];
    foreach ($sources as $source) {
      try {
        // An environment is one of a collection: a source of another one takes its own default.
        $chosen = $environment !== null && $environment->getSourceGroup() === $source->getSourceGroup() ? $environment : null;
        $snapshot = $this->snapshotBuilder->buildSnapshot($source, null, $chosen);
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
