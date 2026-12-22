<?php

declare(strict_types=1);

namespace App\Ai\Message;

/**
 * The AI analyses of a scheduled run's changed comparisons, on the ai queue: a slow provider never delays the
 * captures. The run stays running until they are done, then AnalyzeScheduleRunHandler finishes it with what the
 * capture worker counted.
 */
final class AnalyzeScheduleRun
{
  /**
   * @param list<int>    $comparisonIds the changed comparisons of the run
   * @param list<string> $errors        those of the captures and comparisons, already translated
   */
  public function __construct(
    public readonly int $runId,
    public readonly array $comparisonIds,
    public readonly int $captured,
    public readonly ?int $compared,
    public readonly array $errors,
  ) {
  }
}
