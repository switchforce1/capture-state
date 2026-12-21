<?php

declare(strict_types=1);

namespace App\Journey\Visual;

use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Repository\WebJourneyRunRepository;
use App\Repository\WebJourneyScreenshotRepository;

/**
 * Visual regression of a web journey: compares the screenshots of a finished test, step
 * by step (same index, same action), with those of the journey's reference test or, without
 * one, of its latest passed test. Records the result on the run (WebJourneyRun::getVisual())
 * and the highlight images beside the screenshots.
 */
final class VisualCheck
{
  public function __construct(
    private readonly WebJourneyRunRepository $runs,
    private readonly WebJourneyScreenshotRepository $screenshots,
    private readonly ScreenshotDiff $diff,
  ) {
  }

  /** Whether a step went beyond the threshold, for a journey that fails then; false when nothing was compared. */
  public function check(WebJourneyRun $run): bool
  {
    $journey = $run->getJourney();
    $run->setVisual(null);
    if (!$journey->hasVisualCheck() || !$run->hasScreenshots()) {
      return false;
    }
    $baseline = $this->baseline($run);
    if ($baseline === null) {
      return false;
    }

    $before = [];
    foreach ($baseline->getSteps() as $step) {
      if ($step['screenshot'] ?? false) {
        $before[$step['index']] = $step['action'];
      }
    }
    $threshold = $journey->getVisualThreshold();
    $steps = [];
    $max = 0.0;
    foreach ($run->getSteps() as $step) {
      if (!($step['screenshot'] ?? false)) {
        continue;
      }
      $index = $step['index'];
      if (($before[$index] ?? null) !== $step['action']) {
        // A step the reference did not take, or not the same way: the pages do not correspond.
        $steps[] = ['index' => $index, 'compared' => false, 'reason' => 'no_step', 'ratio' => 0.0, 'diff' => false];
        continue;
      }
      $old = $this->screenshots->find((int) $baseline->getId(), $index);
      $new = $this->screenshots->find((int) $run->getId(), $index);
      if ($old === null || $new === null) {
        $steps[] = ['index' => $index, 'compared' => false, 'reason' => 'no_step', 'ratio' => 0.0, 'diff' => false];
        continue;
      }
      $result = $this->diff->compare($old, $new);
      $kept = $result['diff'] !== null && $this->screenshots->saveDiff((int) $run->getId(), $index, $result['diff']);
      // Another size is a change of the whole page.
      $ratio = $result['compared'] || $result['reason'] === 'size' ? $result['ratio'] : 0.0;
      $max = max($max, $ratio);
      $steps[] = ['index' => $index, 'compared' => $result['compared'], 'reason' => $result['reason'], 'ratio' => $ratio, 'diff' => $kept];
    }
    if ($steps === []) {
      return false;
    }

    $exceeded = $max > $threshold;
    $run->setVisual([
      'baseline' => (int) $baseline->getId(),
      'baseline_at' => ($baseline->getStartedAt() ?? $baseline->getQueuedAt())->format(\DATE_ATOM),
      'threshold' => $threshold,
      'mode' => $journey->getVisualCheck(),
      'max' => $max,
      'failed' => $exceeded,
      'steps' => $steps,
    ]);

    return $exceeded && $journey->getVisualCheck() === WebJourney::VISUAL_FAIL;
  }

  /** The reference test, if it is another one with screenshots, else the latest passed test before this one. */
  private function baseline(WebJourneyRun $run): ?WebJourneyRun
  {
    $reference = $run->getJourney()->getReferenceRun();
    if ($reference !== null && $reference->getId() !== $run->getId() && $reference->hasScreenshots()) {
      return $reference;
    }

    return $this->runs->latestPassedBefore($run);
  }
}
