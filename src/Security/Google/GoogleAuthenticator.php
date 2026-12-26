<?php

declare(strict_types=1);

namespace App\Security\Google;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Signs in with the answer of Google, on the callback of App\Controller\GoogleController. Two-factor
 * authentication, when the user turned it on, is still asked for afterwards.
 */
final class GoogleAuthenticator extends AbstractAuthenticator
{
  use TargetPathTrait;

  /** Session key: the state, nonce and PKCE verifier of the sign-in under way, usable once. */
  public const string PENDING = 'google_sign_in';

  public function __construct(
    private readonly GoogleClient $google,
    private readonly GoogleAccounts $accounts,
    private readonly UrlGeneratorInterface $urls,
  ) {
  }

  public function supports(Request $request): bool
  {
    return $request->attributes->get('_route') === 'app_google_callback' && $this->google->isEnabled();
  }

  public function authenticate(Request $request): Passport
  {
    $pending = $request->getSession()->remove(self::PENDING);
    $state = $request->query->getString('state');
    if (!is_array($pending) || $state === '' || !hash_equals($pending['state'], $state)) {
      throw new CustomUserMessageAuthenticationException('google.error.expired');
    }
    if ($request->query->has('error')) {
      throw new CustomUserMessageAuthenticationException($request->query->getString('error') === 'access_denied' ? 'google.error.cancelled' : 'google.error.failed');
    }
    $code = $request->query->getString('code');
    if ($code === '') {
      throw new CustomUserMessageAuthenticationException('google.error.failed');
    }

    $user = $this->accounts->signIn($this->google->identity($code, $pending['nonce'], $pending['verifier']));

    return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));
  }

  public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
  {
    return new RedirectResponse($this->getTargetPath($request->getSession(), $firewallName) ?? $this->urls->generate('admin'));
  }

  public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
  {
    $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);

    return new RedirectResponse($this->urls->generate('app_login'));
  }
}
