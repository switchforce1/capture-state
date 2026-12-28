<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/** On a source: no rule of App\Http\UrlBlocklist forbids its address. */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AllowedUrl extends Constraint
{
  public function getTargets(): string
  {
    return self::CLASS_CONSTRAINT;
  }
}
