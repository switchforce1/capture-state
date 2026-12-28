<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\UrlRule;
use App\Http\UrlBlocklist;
use App\Repository\UrlRuleRepository;
use App\Translation\UserRuntimeException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

final class ValidUrlRuleValidator extends ConstraintValidator
{
  /** Without a repository, only the value is checked. */
  public function __construct(private readonly ?UrlRuleRepository $rules = null)
  {
  }

  public function validate(mixed $value, Constraint $constraint): void
  {
    if (!$value instanceof UrlRule) {
      return;
    }
    try {
      $value->setValue(UrlBlocklist::normalize($value->getKind(), $value->getValue()));
    } catch (UserRuntimeException $error) {
      $this->refuse($error->getMessage(), $error->getParameters());

      return;
    }
    $organization = $value->getOrganization()?->getId();
    if ($this->rules?->exists($organization, $value->getTeam()?->getId(), $value->getKind(), $value->getValue(), $value->getId()) === true) {
      $this->refuse('url_rule.error.duplicate', ['value' => $value->getValue()]);
    } elseif ($value->getId() === null && $this->rules !== null && $this->rules->count($organization) >= UrlRuleRepository::MAX_RULES) {
      $this->refuse('url_rule.error.too_many', ['max' => UrlRuleRepository::MAX_RULES]);
    }
  }

  /** @param array<string, mixed> $parameters */
  private function refuse(string $key, array $parameters): void
  {
    $this->context->buildViolation($key, $parameters)->setTranslationDomain('messages')->atPath('value')->addViolation();
  }
}
