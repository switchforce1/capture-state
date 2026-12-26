<?php

declare(strict_types=1);

namespace App\Security\Google;

use App\Audit\AuditLog;
use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * The account of a Google identity: the one already linked to it, else the one with its address, which is
 * linked, else a new one without password (its owner can set one with « Mot de passe oublié ? »).
 */
final class GoogleAccounts
{
  public function __construct(
    private readonly EntityManagerInterface $manager,
    private readonly AuditLog $audit,
  ) {
  }

  public function signIn(GoogleIdentity $identity): User
  {
    $users = $this->manager->getRepository(User::class);
    $user = $users->findOneBy(['googleId' => $identity->id]);
    if ($user !== null) {
      return $user;
    }

    $user = $users->findOneBy(['email' => $identity->email]);
    $new = $user === null;
    if ($new) {
      $user = new User($identity->email);
      $this->manager->persist($user);
    } elseif ($user->getGoogleId() !== null || !$identity->authoritative) {
      // Another Google account holds it, or Google does not run this mailbox: someone who once had
      // the address must not get into the account of whoever has it now.
      throw new CustomUserMessageAuthenticationException('google.error.use_password');
    }

    $user->setGoogleId($identity->id);
    try {
      $this->manager->flush();
    } catch (UniqueConstraintViolationException) {
      // Two sign-ins at once: the other one created the account, the next try finds it.
      throw new CustomUserMessageAuthenticationException('google.error.failed');
    }
    $this->audit->record($new ? AuditLog::GOOGLE_REGISTERED : AuditLog::GOOGLE_LINKED, 'user', $user->getId(), $user->getUserIdentifier(), actor: $user);

    return $user;
  }
}
