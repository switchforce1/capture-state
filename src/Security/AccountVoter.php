<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * What application administrators, and only them, may do to an account: disable or delete it (MANAGE),
 * and sign in as its user (IMPERSONATE, switch_user in security.yaml) while it is enabled. Never to
 * their own, nor to another administrator's: app:user:administrator --revoke comes first.
 *
 * @extends Voter<string, User>
 */
final class AccountVoter extends Voter
{
  public const string IMPERSONATE = 'IMPERSONATE';
  public const string MANAGE = 'MANAGE_ACCOUNT';

  protected function supports(string $attribute, mixed $subject): bool
  {
    return in_array($attribute, [self::IMPERSONATE, self::MANAGE], true);
  }

  protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
  {
    $user = $token->getUser();

    return $user instanceof User && $subject instanceof User
      // The token's roles, not the user's: none before the second factor, the target's while impersonating.
      && in_array(User::ROLE_ADMINISTRATOR, $token->getRoleNames(), true)
      && $user->getId() !== $subject->getId()
      && !$subject->isAdministrator()
      && ($attribute === self::MANAGE || $subject->isEnabled());
  }
}
