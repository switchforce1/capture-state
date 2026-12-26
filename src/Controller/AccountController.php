<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Security\Google\GoogleClient;
use App\Security\PasswordResetMailer;
use App\Translation\TranslatesMessages;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class AccountController extends AbstractController
{
  use TranslatesMessages;

  public function __construct(
    private readonly EntityManagerInterface $manager,
    private readonly UserPasswordHasherInterface $hasher,
    private readonly UriSigner $signer,
    private readonly GoogleClient $google,
  ) {
  }

  #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
  public function register(Request $request): Response
  {
    return $this->editPassword($request, true);
  }

  #[Route('/password-reset', name: 'app_password_reset', methods: ['GET', 'POST'])]
  public function reset(Request $request, PasswordResetMailer $mailer): Response
  {
    if (!$request->query->has('_hash') && $request->isMethod('POST')) {
      if (!$this->isCsrfTokenValid('request_password_reset', $request->request->getString('_token'))) {
        throw $this->createAccessDeniedException();
      }

      $email = User::normalizeEmail($request->request->getString('email'));
      if (strlen($email) <= 180 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $mailer->send($email, $request->getClientIp());
        $this->flash('password_reset_requested', 'flash.reset_link_sent');

        return $this->redirectToRoute('app_password_reset', status: Response::HTTP_SEE_OTHER);
      }

      return $this->editPassword($request, false, $this->trans('error.invalid_email'), $email);
    }

    return $this->editPassword($request, false);
  }

  private function editPassword(Request $request, bool $register, ?string $error = null, string $requestedEmail = ''): Response
  {
    $email = $request->query->getString('email');
    $hasLink = $request->query->has('_hash');
    $valid = $hasLink && $this->signer->check($request->getRequestUri())
      && strlen($email) <= 180 && filter_var($email, FILTER_VALIDATE_EMAIL);
    $user = null;
    if ($valid) {
      $user = $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
      $valid = $register ? $user === null : $this->matchesPassword($user, $request);
    }

    if ($valid && $request->isMethod('POST')) {
      if (!$this->isCsrfTokenValid($register ? 'register' : 'reset_password', $request->request->getString('_token'))) {
        throw $this->createAccessDeniedException();
      }

      $password = $request->request->getString('password');
      if (mb_strlen($password) < 12 || strlen($password) > 72) {
        $error = $this->trans('error.password_rules');
      } elseif ($password !== $request->request->getString('confirmation')) {
        $error = $this->trans('error.password_mismatch');
      } else {
        try {
          $saved = $this->manager->wrapInTransaction(function () use ($register, $user, $email, $request, $password): bool {
            if ($register) {
              $user = new User($email);
              $this->manager->persist($user);
            } else {
              $this->manager->refresh($user, LockMode::PESSIMISTIC_WRITE);
              if (!$this->matchesPassword($user, $request)) {
                return false;
              }
            }

            $user->setPassword($this->hasher->hashPassword($user, $password));

            return true;
          });
        } catch (UniqueConstraintViolationException) {
          $saved = false;
        }

        if ($saved) {
          $this->flash('success', $register ? 'flash.account_created' : 'flash.password_changed');
          return $this->redirectToRoute('app_login', status: Response::HTTP_SEE_OTHER);
        }
        $valid = false;
      }
    }

    return $this->render('security/account.html.twig', [
      'register' => $register,
      'email' => $email,
      'has_link' => $hasLink,
      'valid' => $valid,
      'error' => $error,
      'requested_email' => $requestedEmail,
      'google_enabled' => $this->google->isEnabled(),
    ], new Response(status: $hasLink && !$valid ? Response::HTTP_BAD_REQUEST : Response::HTTP_OK, headers: [
      'Cache-Control' => 'no-store',
      'Referrer-Policy' => 'no-referrer',
    ]));
  }

  private function matchesPassword(?User $user, Request $request): bool
  {
    return $user !== null && hash_equals(hash('sha256', $user->getPassword()), $request->query->getString('state'));
  }
}
