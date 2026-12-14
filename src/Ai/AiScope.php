<?php

declare(strict_types=1);

namespace App\Ai;

/**
 * Holds an AI conversation to its subject (a capture, a comparison). The prompt
 * makes the AI open every answer with a verdict line; the server keeps the
 * answer only when that line says the question is in scope. Any other answer,
 * the verdict missing included, gives null and is replaced by a fixed refusal,
 * so that what the AI wrote outside the scope is neither shown nor stored.
 */
final class AiScope
{
  public const string IN_SCOPE = '[[DANS_LE_PERIMETRE]]';
  public const string OUT_OF_SCOPE = '[[HORS_PERIMETRE]]';

  /** The part of a system prompt that asks for the verdict line. */
  public const string VERDICT_RULES = <<<'RULES'
    Format obligatoire de chaque réponse :
    - Si la question est hors périmètre, réponds uniquement par la ligne [[HORS_PERIMETRE]], sans rien d’autre.
    - Sinon, la première ligne est exactement [[DANS_LE_PERIMETRE]], puis ta réponse à partir de la ligne suivante.
    RULES;

  /**
   * Reads the verdict line of an answer.
   *
   * @return string|null the answer without its verdict line, or null when the question is out of scope or the verdict is missing
   */
  public static function answer(string $answer): ?string
  {
    $answer = ltrim($answer);
    if (!str_starts_with($answer, self::IN_SCOPE)) {
      return null;
    }
    $answer = trim(substr($answer, strlen(self::IN_SCOPE)));
    // The answer itself, without a code block around it.
    if (preg_match('/\A```(?:markdown|md)?[ \t]*\R(.*)\R```\z/is', $answer, $matches)) {
      $answer = trim($matches[1]);
    }
    // A verdict repeated further down, or both verdicts, is not a clean answer.
    if ($answer === '' || str_contains($answer, self::OUT_OF_SCOPE) || str_contains($answer, self::IN_SCOPE)) {
      return null;
    }

    return $answer;
  }

  /**
   * The previous exchanges that may go back to the AI: refused ones stay out,
   * so that an attempt to leave the scope is not carried over to the next question.
   *
   * @template T of array{in_scope?: bool}
   *
   * @param list<T> $conversation
   *
   * @return list<T>
   */
  public static function context(array $conversation, int $limit): array
  {
    return array_slice(array_values(array_filter($conversation, static fn (array $exchange): bool => $exchange['in_scope'] ?? true)), -$limit);
  }
}
