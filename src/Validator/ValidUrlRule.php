<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/** On a UrlRule: puts its value in the form addresses are compared in, or says what is wrong with it. */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ValidUrlRule extends Constraint
{
  public function getTargets(): string
  {
    return self::CLASS_CONSTRAINT;
  }
}
