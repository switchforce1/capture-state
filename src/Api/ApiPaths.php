<?php

declare(strict_types=1);

namespace App\Api;

/** The paths served to programs with a personal access token: the API and the MCP endpoint. */
final class ApiPaths
{
  public const string PATTERN = '^/(?:api|mcp)(?:/|$)';

  public static function matches(string $path): bool
  {
    return preg_match('#'.self::PATTERN.'#', $path) === 1;
  }
}
