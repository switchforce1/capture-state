<?php

declare(strict_types=1);

namespace App\Security\Google;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Google's OpenID Connect sign-in, by the authorization code flow with PKCE. It is off, and its button
 * hidden, until GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are set. Only the identity is asked for: no
 * token of Google is kept.
 */
final class GoogleClient
{
  private const string AUTHORIZATION_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
  private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';
  private const array ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];
  /** Seconds of clock difference accepted on the ID token's expiry. */
  private const int LEEWAY = 60;

  public function __construct(
    #[Autowire(service: 'app.google_http_client')]
    private readonly HttpClientInterface $client,
    private readonly UrlGeneratorInterface $urls,
    private readonly LoggerInterface $logger,
    #[Autowire(env: 'GOOGLE_CLIENT_ID')]
    private readonly string $clientId,
    #[Autowire(env: 'GOOGLE_CLIENT_SECRET')]
    private readonly string $clientSecret,
    #[Autowire(env: 'PASSWORD_RESET_BASE_URL')]
    private readonly string $baseUrl,
  ) {
  }

  public function isEnabled(): bool
  {
    return $this->clientId !== '' && $this->clientSecret !== '';
  }

  public function authorizationUrl(string $state, string $nonce, string $verifier): string
  {
    return self::AUTHORIZATION_URL.'?'.http_build_query([
      'client_id' => $this->clientId,
      'redirect_uri' => $this->redirectUri(),
      'response_type' => 'code',
      'scope' => 'openid email',
      'state' => $state,
      'nonce' => $nonce,
      'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
      'code_challenge_method' => 'S256',
      'prompt' => 'select_account',
    ], '', '&', PHP_QUERY_RFC3986);
  }

  /** Trades the code of the callback for the identity of the person who signed in. */
  public function identity(string $code, string $nonce, string $verifier): GoogleIdentity
  {
    try {
      $answer = $this->client->request('POST', self::TOKEN_URL, [
        'body' => [
          'grant_type' => 'authorization_code',
          'code' => $code,
          'client_id' => $this->clientId,
          'client_secret' => $this->clientSecret,
          'redirect_uri' => $this->redirectUri(),
          'code_verifier' => $verifier,
        ],
        'timeout' => 10,
        'max_duration' => 15,
        'max_redirects' => 0,
      ])->toArray();
    } catch (ExceptionInterface $error) {
      // Never the message's details: the answer may hold tokens.
      $this->logger->error('Google sign-in: the code could not be exchanged.', ['exception_class' => $error::class, 'code' => $error->getCode()]);
      throw new CustomUserMessageAuthenticationException('google.error.failed');
    }

    $claims = $this->claims($answer['id_token'] ?? null);
    $audience = $claims['aud'] ?? null;
    $email = $claims['email'] ?? null;
    $id = $claims['sub'] ?? null;
    if (!in_array($claims['iss'] ?? null, self::ISSUERS, true)
      || $audience !== $this->clientId
      || !is_int($claims['exp'] ?? null) || $claims['exp'] + self::LEEWAY < time()
      || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])
      || !is_string($id) || $id === '' || strlen($id) > 255) {
      $this->logger->error('Google sign-in: the ID token was refused.');
      throw new CustomUserMessageAuthenticationException('google.error.failed');
    }

    $email = is_string($email) ? User::normalizeEmail($email) : '';
    if (($claims['email_verified'] ?? null) !== true || strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      throw new CustomUserMessageAuthenticationException('google.error.email_not_verified');
    }

    // See https://developers.google.com/identity/gsi/web/guides/verify-google-id-token
    $hosted = is_string($claims['hd'] ?? null) && $claims['hd'] !== '';

    return new GoogleIdentity($id, $email, $hosted || str_ends_with($email, '@gmail.com'));
  }

  /** The public address, not the request's: Google only accepts the one declared in its console. */
  private function redirectUri(): string
  {
    return rtrim($this->baseUrl, '/').$this->urls->generate('app_google_callback', [], UrlGeneratorInterface::ABSOLUTE_PATH);
  }

  /**
   * The claims of the ID token. Its signature is not checked: it comes straight from Google over TLS,
   * which OpenID Connect accepts instead (Core 1.0, 3.1.3.7). Never pass a token received from a browser.
   *
   * @return array<string, mixed>
   */
  private function claims(mixed $token): array
  {
    $parts = is_string($token) ? explode('.', $token) : [];
    if (count($parts) !== 3) {
      return [];
    }
    $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);

    return is_array($claims) ? $claims : [];
  }

  private static function base64Url(string $bytes): string
  {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }
}
