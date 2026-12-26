<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Google\GoogleAuthenticator;
use App\Security\Google\GoogleClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Sign-in and registration with a Google account; both are 404 while it is not configured. */
final class GoogleController extends AbstractController
{
  #[Route('/login/google', name: 'app_google_start', methods: ['GET'])]
  public function start(Request $request, GoogleClient $google): Response
  {
    if (!$google->isEnabled()) {
      throw $this->createNotFoundException();
    }
    if ($this->getUser() !== null) {
      return $this->redirectToRoute('admin');
    }

    $pending = ['state' => bin2hex(random_bytes(32)), 'nonce' => bin2hex(random_bytes(32)), 'verifier' => bin2hex(random_bytes(32))];
    $request->getSession()->set(GoogleAuthenticator::PENDING, $pending);

    $response = $this->redirect($google->authorizationUrl($pending['state'], $pending['nonce'], $pending['verifier']));
    $response->headers->set('Cache-Control', 'no-store');

    return $response;
  }

  /** Handled by GoogleAuthenticator, unless Google sign-in is not configured. */
  #[Route('/login/google/callback', name: 'app_google_callback', methods: ['GET'])]
  public function callback(): never
  {
    throw $this->createNotFoundException();
  }
}
