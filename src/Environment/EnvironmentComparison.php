<?php

declare(strict_types=1);

namespace App\Environment;

use App\Builder\SourceGroupCaptureBuilder;
use App\Builder\SourceGroupComparisonBuilder;
use App\Entity\Environment;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * "Staging against prod" in one go: captures a collection in two of its
 * environments, then compares the captures source by source, the first
 * environment as capture 1. Sources that fail are skipped, as in any collection capture.
 */
final class EnvironmentComparison
{
  public function __construct(
    private readonly SourceGroupCaptureBuilder $captures,
    private readonly SourceGroupComparisonBuilder $comparisons,
    private readonly EntityManagerInterface $entityManager,
    private readonly ClockInterface $clock,
  ) {
  }

  /**
   * @return array{comparison: ?SourceGroupComparison, compared: int, failed: int, errors: list<string>}
   *         the collection comparison, null when one of the environments gave no capture
   *
   * @throws UserRuntimeException when the environments are the same or of two collections
   */
  public function compare(Environment $first, Environment $second, string $reason): array
  {
    $group = $first->getSourceGroup();
    if ($group === null || $second->getSourceGroup() !== $group) {
      throw new UserRuntimeException('environment.error.other_collection', ['name' => (string) $group?->getName(), 'environment' => (string) $second->getName()]);
    }
    if ($first === $second) {
      throw new UserRuntimeException('environment.error.same');
    }

    $errors = [];
    $captures = [];
    foreach ([$first, $second] as $environment) {
      $capture = (new SourceGroupSnapshot())
        ->setSourceGroup($group)
        ->setEnvironment($environment)
        ->setName(sprintf('%s · %s · %s', $group->getName(), $environment->getName(), $this->clock->now()->format('Y-m-d H:i')));
      ['snapshots' => $snapshots, 'errors' => $captureErrors] = $this->captures->capture($capture);
      array_push($errors, ...$captureErrors);
      if ($snapshots === []) {
        $captures[] = null;
        continue;
      }
      $this->entityManager->persist($capture);
      foreach ($snapshots as $snapshot) {
        $this->entityManager->persist($snapshot);
      }
      $captures[] = $capture;
    }
    // Saved first: the comparison reads the captures of each collection capture back.
    $this->entityManager->flush();
    if (in_array(null, $captures, true)) {
      return ['comparison' => null, 'compared' => 0, 'failed' => 0, 'errors' => $errors];
    }

    $comparison = (new SourceGroupComparison())
      ->setReason(mb_substr(sprintf('%s : %s / %s', $reason, $first->getName(), $second->getName()), 0, 255))
      ->setSourceGroupSnapshot1($captures[0])
      ->setSourceGroupSnapshot2($captures[1]);
    $this->entityManager->persist($comparison);
    ['comparisons' => $comparisons, 'failed' => $failed] = $this->comparisons->buildComparisons($comparison);
    foreach ($comparisons as $item) {
      $this->entityManager->persist($item);
    }
    $this->entityManager->flush();

    return ['comparison' => $comparison, 'compared' => count($comparisons), 'failed' => $failed, 'errors' => $errors];
  }
}
