<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\ApiTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/** Authenticates the API and the MCP server with a personal access token (Authorization: Bearer). */
final class ApiTokenHandler implements AccessTokenHandlerInterface
{
  public function __construct(
    private readonly ApiTokenRepository $tokens,
    private readonly EntityManagerInterface $entityManager,
  ) {
  }

  public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
  {
    $userId = $this->tokens->authenticate($accessToken) ?? throw new BadCredentialsException('Invalid credentials.');
    $user = $this->entityManager->getRepository(User::class)->find($userId) ?? throw new BadCredentialsException('Invalid credentials.');

    return new UserBadge($user->getUserIdentifier(), static fn (): User => $user);
  }
}
