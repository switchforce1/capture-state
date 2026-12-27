<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refuses a disabled account, whichever way it signs in: password, Google, API token, or an
 * administrator as this user. Sessions already open end by User::getRoles().
 */
final class AccountChecker implements UserCheckerInterface
{
  public function checkPreAuth(UserInterface $user): void
  {
  }

  /** Once the password is checked: only its owner learns that the account is disabled. */
  public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
  {
    if ($user instanceof User && !$user->isEnabled()) {
      throw new CustomUserMessageAccountStatusException('user_list.error.disabled');
    }
  }
}
