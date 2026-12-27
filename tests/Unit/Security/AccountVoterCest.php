<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Entity\User;
use App\Security\AccountVoter;
use PHPUnit\Framework\Assert;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Tests\Support\UnitTester;

final class AccountVoterCest
{
  public function onlyAdministratorsActAsUsersWhoAreNot(UnitTester $I): void
  {
    $admin = self::user(1, true);
    $user = self::user(2);
    $other = self::user(3);
    $token = static fn (User $user): UsernamePasswordToken => new UsernamePasswordToken($user, 'main', $user->getRoles());
    $granted = static fn ($token, mixed $subject): bool => (new AccountVoter())->vote($token, $subject, [AccountVoter::IMPERSONATE]) === VoterInterface::ACCESS_GRANTED;

    Assert::assertTrue($granted($token($admin), $user));
    Assert::assertFalse($granted($token($user), $other), 'A user.');
    Assert::assertFalse($granted($token($admin), $admin), 'Themselves.');
    Assert::assertFalse($granted($token($admin), self::user(4, true)), 'Another administrator.');
    Assert::assertFalse($granted($token($admin), null));
    $other->setEnabled(false);
    Assert::assertFalse($granted($token($admin), $other), 'A disabled account.');
    $manages = static fn (User $by, User $subject): bool => (new AccountVoter())->vote($token($by), $subject, [AccountVoter::MANAGE]) === VoterInterface::ACCESS_GRANTED;
    Assert::assertSame([true, false, false, false], [$manages($admin, $other), $manages($admin, $admin), $manages($admin, self::user(4, true)), $manages($user, $other)]);
    // Before the second factor, the token has no role.
    Assert::assertFalse($granted(new UsernamePasswordToken($admin, 'main', []), $user));
    Assert::assertFalse($granted(new SwitchUserToken($user, 'main', $user->getRoles(), $token($admin)), $other), 'While impersonating.');
  }

  private static function user(int $id, bool $administrator = false): User
  {
    $user = new User("user$id@example.test");
    $user->setAdministrator($administrator);
    (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

    return $user;
  }
}
