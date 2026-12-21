<?php

declare(strict_types=1);

namespace App\Import;

use App\Entity\Environment;

/**
 * Names of imported variables, valid for an environment (Environment::NAME_PATTERN).
 */
final class Variables
{
  /** "api-key" stays, "X Token" becomes "X_Token", "1id" becomes "_1id". */
  public static function name(string $name): string
  {
    $name = preg_replace('/[^A-Za-z0-9_.\-]+/', '_', trim($name)) ?? '';
    if ($name === '' || preg_match('/^[A-Za-z_]/', $name) !== 1) {
      $name = '_'.$name;
    }

    return substr($name, 0, 64);
  }

  public static function isValid(string $name): bool
  {
    return preg_match('/^'.Environment::NAME_PATTERN.'$/', $name) === 1;
  }
}
