<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Source;
use App\Http\UrlBlocklist;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

final class AllowedUrlValidator extends ConstraintValidator
{
  public function __construct(private readonly UrlBlocklist $blocklist = new UrlBlocklist())
  {
  }

  public function validate(mixed $value, Constraint $constraint): void
  {
    if ($value instanceof Source && null !== $rule = $this->blocklist->ruleAgainst($value)) {
      $this->context->buildViolation('url_rule.error.blocked', UrlBlocklist::parameters($rule) + ['name' => (string) $value->getLabel()])
        ->setTranslationDomain('messages')
        ->atPath('url')
        ->addViolation();
    }
  }
}
