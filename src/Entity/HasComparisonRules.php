<?php

declare(strict_types=1);

namespace App\Entity;

use App\Comparison\ComparisonRules;
use App\Comparison\RulesSyntaxException;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Comparison rules of a collection or a source (see ComparisonRules), stored as a
 * list and edited as text, one rule per line.
 */
trait HasComparisonRules
{
  /** @var list<array<string, mixed>>|null */
  #[ORM\Column(type: 'json', nullable: true)]
  private ?array $comparisonRules = null;

  /** Form only: the text that did not parse, and its error. */
  private ?string $comparisonRulesDraft = null;
  private ?RulesSyntaxException $comparisonRulesError = null;

  /** @return list<array<string, mixed>>|null */
  public function getComparisonRules(): ?array
  {
    return $this->comparisonRules;
  }

  /** @param list<array<string, mixed>>|null $rules */
  public function setComparisonRules(?array $rules): self
  {
    $this->comparisonRules = $rules === [] ? null : $rules;

    return $this;
  }

  public function getComparisonRulesText(): ?string
  {
    return $this->comparisonRulesDraft ?? (ComparisonRules::fromArrays($this->comparisonRules)->toText() ?: null);
  }

  public function setComparisonRulesText(?string $text): self
  {
    $this->comparisonRulesDraft = null;
    $this->comparisonRulesError = null;
    try {
      $this->setComparisonRules(ComparisonRules::fromText($text)->toArray());
    } catch (RulesSyntaxException $exception) {
      // Kept as typed, so the form shows it again with the error.
      $this->comparisonRulesDraft = $text;
      $this->comparisonRulesError = $exception;
    }

    return $this;
  }

  #[Assert\Callback]
  public function validateComparisonRules(ExecutionContextInterface $context): void
  {
    if ($this->comparisonRulesError !== null) {
      $context->buildViolation($this->comparisonRulesError->getMessage())
        ->setParameters(['line' => $this->comparisonRulesError->ruleLine, ...$this->comparisonRulesError->parameters])
        ->setTranslationDomain('messages')
        ->atPath('comparisonRulesText')
        ->addViolation();
    }
  }
}
