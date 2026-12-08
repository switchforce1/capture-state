<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class AccountLinkGenerator
{
  public function __construct(
    private readonly UrlGeneratorInterface $urls,
    private readonly UriSigner $signer,
  ) {
  }

  public function generate(string $baseUrl, string $email, ?User $user): string
  {
    $parameters = ['email' => $email];
    if ($user !== null) {
      $parameters['state'] = hash('sha256', $user->getPassword());
    }

    $path = $this->urls->generate(
      $user === null ? 'app_register' : 'app_password_reset',
      $parameters,
      UrlGeneratorInterface::ABSOLUTE_PATH,
    );

    return rtrim($baseUrl, '/').$this->signer->sign($path, new \DateInterval('PT30M'));
  }
}
