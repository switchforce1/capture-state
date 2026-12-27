<?php

declare(strict_types=1);

namespace App\Asset;

use Symfony\Component\Asset\VersionStrategy\VersionStrategyInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Versions the files of public/ that Encore does not build with a hash of their content, so that a browser
 * never keeps an outdated script next to a newer page: asset('js/cookie-consent.js', 'public').
 */
final class PublicFileVersion implements VersionStrategyInterface
{
  /** @var array<string, string> */
  private array $versions = [];

  public function __construct(
    #[Autowire('%kernel.project_dir%/public')]
    private readonly string $directory,
  ) {
  }

  public function getVersion(string $path): string
  {
    $file = $this->directory.'/'.ltrim($path, '/');

    return $this->versions[$path] ??= is_file($file) ? hash_file('xxh32', $file) : '';
  }

  public function applyVersion(string $path): string
  {
    $version = $this->getVersion($path);

    return $version === '' ? $path : $path.'?v='.$version;
  }
}
