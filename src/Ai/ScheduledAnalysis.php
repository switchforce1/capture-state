<?php

declare(strict_types=1);

namespace App\Ai;

use App\Builder\ComparisonBuilder;
use App\Entity\CaptureSchedule;
use App\Entity\Comparison;
use App\Repository\AiComparisonAnalysisRepository;
use App\Translation\UserMessageException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The AI analysis of the comparisons made by a scheduled run, recorded in each
 * comparison's history as if its owner had asked for it.
 */
final class ScheduledAnalysis
{
  /** A run analyses at most this many comparisons, to bound its cost and duration. */
  public const MAX_PER_RUN = 10;

  public function __construct(
    private readonly AiComparison $ai,
    private readonly ScheduleConnectorResolver $connectors,
    private readonly ComparisonBuilder $comparisonBuilder,
    private readonly AiComparisonAnalysisRepository $analyses,
    private readonly TranslatorInterface $translator,
    private readonly ?AiUsage $usage = null,
  ) {
  }

  /**
   * Comparisons without any change are skipped: there is nothing to explain.
   *
   * @param list<Comparison> $comparisons persisted
   *
   * @return array{int, list<string>} the number of analyses recorded, and the errors
   */
  public function analyze(CaptureSchedule $schedule, array $comparisons): array
  {
    $owner = $schedule->getOwner();
    try {
      $connector = $this->connectors->resolve($schedule);
    } catch (UserMessageException $exception) {
      return [0, [$exception->trans($this->translator)]];
    }
    $diff = $schedule->getAiMode() === CaptureSchedule::AI_DIFF;
    $prompt = AiComparison::promptFor($diff ? AiComparison::DIFF_PROMPT : AiComparison::SYSTEM_PROMPT, $schedule->getAiLocale());

    $recorded = 0;
    $errors = [];
    $changed = array_values(array_filter($comparisons, static fn (Comparison $comparison): bool => $comparison->isChanged()));
    foreach (array_slice($changed, 0, self::MAX_PER_RUN) as $comparison) {
      $source = (string) $comparison->getSource()?->getLabel();
      try {
        $explain = fn (): string => $diff
          ? $this->ai->explain($connector['provider'], $connector['model'], $connector['key'], ComparisonBuilder::masked($comparison, (string) $comparison->getMainData()), $prompt)
          : $this->ai->explainFiles($connector['provider'], $connector['model'], $connector['key'], $this->comparisonBuilder->captureFiles($comparison), $prompt);
        // Counted for the owner and the schedule, whose ceiling may refuse it, see AiUsage.
        $markdown = $this->usage === null || $owner === null
          ? $explain()
          : $this->usage->within((int) $owner->getId(), $connector['id'], AiUsage::FEATURE_ANALYSIS, $schedule, $explain);
        $this->analyses->record(
          $comparison,
          $owner,
          $diff ? AiComparisonAnalysisRepository::MODE_DIFF : AiComparisonAnalysisRepository::MODE_CAPTURES,
          $connector['provider']->value,
          $connector['model'],
          $schedule->getAiLocale(),
          $markdown,
        );
        ++$recorded;
      } catch (UserMessageException $exception) {
        $errors[] = $source.' : '.$exception->trans($this->translator);
        if (in_array($exception->getMessage(), ['error.ai_key_refused', 'error.ai_access_refused', 'error.ai_quota', 'error.ai_model_not_found', 'ai_usage.error.schedule_limit'], true)) {
          // The next requests would be refused the same way.
          break;
        }
      } catch (\JsonException|\InvalidArgumentException) {
        $errors[] = $source.' : '.$this->translator->trans('error.comparison_unreadable');
      }
    }
    if (count($changed) > self::MAX_PER_RUN) {
      $errors[] = $this->translator->trans('schedule.ai_limited', ['count' => self::MAX_PER_RUN, 'total' => count($changed)]);
    }

    return [$recorded, $errors];
  }
}
