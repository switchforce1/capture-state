<?php

declare(strict_types=1);

namespace Tests\Functional\Security;

use App\Entity\User;
use App\Kernel;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Tests\Support\FunctionalTester;

/**
 * Sign-in and registration with Google, through the application's own firewall and database: only
 * Google's token endpoint is replaced.
 */
final class GoogleSignInCest
{
  private const string CLIENT = 'test-client.apps.googleusercontent.com';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private Session $session;
  private string $marker;
  /** @var array<string, string|null> the environment before the test */
  private array $environment = [];
  /** @var array<string, mixed> what the application sent to Google */
  private array $sent = [];

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    foreach (['GOOGLE_CLIENT_ID' => self::CLIENT, 'GOOGLE_CLIENT_SECRET' => 'test-secret', 'PASSWORD_RESET_BASE_URL' => 'https://capture.example.test/'] as $name => $value) {
      $this->environment[$name] = $_ENV[$name] ?? null;
      $_ENV[$name] = $_SERVER[$name] = $value;
    }
    $this->marker = 'google-'.bin2hex(random_bytes(6));
    $this->session = new Session(new MockArraySessionStorage());
    $this->sent = [];
    $this->boot();
  }

  public function _after(): void
  {
    $users = $this->connection->fetchFirstColumn('SELECT id FROM app_user WHERE email LIKE ?', [$this->marker.'%']);
    $this->connection->executeStatement('DELETE FROM audit_log WHERE actor_id IN (?)', [$users], [ArrayParameterType::INTEGER]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [$users], [ArrayParameterType::INTEGER]);
    $this->kernel->shutdown();
    foreach ($this->environment as $name => $value) {
      if ($value === null) {
        unset($_ENV[$name], $_SERVER[$name]);
      } else {
        $_ENV[$name] = $_SERVER[$name] = $value;
      }
    }
  }

  public function theButtonIsOnTheLoginAndRegistrationPages(FunctionalTester $I): void
  {
    foreach (['/login', '/register'] as $page) {
      Assert::assertStringContainsString('href="/login/google"', (string) $this->get($page)->getContent());
    }
  }

  public function aNewcomerGetsAnAccountThenFindsItAgain(FunctionalTester $I): void
  {
    $claims = ['sub' => $this->marker, 'email' => $this->marker.'@Example.test'];
    $this->assertSignedIn($this->signIn($claims));

    Assert::assertSame('test-secret', $this->sent['client_secret']);
    Assert::assertSame('https://capture.example.test/login/google/callback', $this->sent['redirect_uri']);
    $user = $this->user($this->marker.'@example.test');
    Assert::assertSame($this->marker, $user?->getGoogleId());
    Assert::assertSame('', $user->getPassword());
    Assert::assertSame(['google.registered'], $this->connection->fetchFirstColumn('SELECT action FROM audit_log WHERE actor_id = ?', [$user->getId()]));

    // The identifier counts, not the address, which may change at Google.
    $this->newVisitor();
    $this->assertSignedIn($this->signIn(['email' => $this->marker.'-renamed@example.test'] + $claims));
    Assert::assertNull($this->user($this->marker.'-renamed@example.test'));
  }

  public function anExistingAccountIsLinkedOnlyWhenGoogleRunsTheMailbox(FunctionalTester $I): void
  {
    $email = $this->marker.'@example.test';
    $id = $this->createUser($email);

    $this->assertRefused($this->signIn(['sub' => $this->marker, 'email' => $email]), 'google.error.use_password');
    Assert::assertNull($this->user($email)?->getGoogleId());

    $this->assertSignedIn($this->signIn(['sub' => $this->marker, 'email' => $email, 'hd' => 'example.test']));
    Assert::assertSame($id, $this->user($email)?->getId());
    Assert::assertSame('kept', $this->user($email)->getPassword());

    // Another Google account with this address does not take it over.
    $this->newVisitor();
    $this->assertRefused($this->signIn(['sub' => $this->marker.'-other', 'email' => $email, 'hd' => 'example.test']), 'google.error.use_password');
  }

  public function twoFactorAuthenticationIsStillAsked(FunctionalTester $I): void
  {
    $email = $this->marker.'@example.test';
    $this->createUser($email, static fn (User $user) => $user->enableTotp('JBSWY3DPEHPK3PXP', []));
    $this->signIn(['sub' => $this->marker, 'email' => $email, 'hd' => 'example.test']);

    Assert::assertInstanceOf(TwoFactorTokenInterface::class, unserialize((string) $this->session->get('_security_main')));
    Assert::assertStringEndsWith('/2fa', (string) $this->get('/admin')->headers->get('Location'));
  }

  public function untrustworthyAnswersAreRefused(FunctionalTester $I): void
  {
    $claims = ['sub' => $this->marker, 'email' => $this->marker.'@example.test'];
    foreach ([
      'google.error.email_not_verified' => [['email_verified' => false]],
      'google.error.failed' => [['aud' => 'another-client'], ['iss' => 'https://evil.test'], ['exp' => time() - 3600], ['nonce' => 'replayed'], ['sub' => '']],
    ] as $error => $cases) {
      foreach ($cases as $case) {
        $this->assertRefused($this->signIn($case + $claims), $error);
      }
    }

    // A callback with a wrong state, or without a sign-in under way, never reaches Google.
    $this->sent = [];
    $this->get('/login/google');
    $this->assertRefused($this->get('/login/google/callback?code=x&state=forged'), 'google.error.expired');
    $this->assertRefused($this->get('/login/google/callback?code=x&state='), 'google.error.expired');
    Assert::assertSame([], $this->sent);
    Assert::assertNull($this->user($claims['email']));

    $this->assertRefused($this->get('/login/google/callback?error=access_denied&state='.$this->start()['state']), 'google.error.cancelled');
    $login = (string) $this->get('/login?_locale=fr')->getContent();
    Assert::assertStringContainsString('La connexion avec Google a été annulée.', $login);
  }

  /** @param array<string, mixed> $claims */
  private function signIn(array $claims): Response
  {
    $query = $this->start();
    $claims += ['iss' => 'https://accounts.google.com', 'aud' => self::CLIENT, 'exp' => time() + 3600, 'nonce' => $query['nonce'], 'email_verified' => true];
    $this->boot(function (string $method, string $url, array $options) use ($claims, $query): MockResponse {
      Assert::assertSame(['POST', 'https://oauth2.googleapis.com/token'], [$method, $url]);
      parse_str($options['body'], $this->sent);
      Assert::assertSame($query['code_challenge'], self::encode(hash('sha256', $this->sent['code_verifier'], true)));

      return new MockResponse(json_encode(['id_token' => 'e30.'.self::encode(json_encode($claims)).'.signature']));
    });

    return $this->get('/login/google/callback?code=the-code&state='.$query['state']);
  }

  /** @return array<string, string> the parameters sent to Google with the visitor */
  private function start(): array
  {
    $location = (string) $this->get('/login/google')->headers->get('Location');
    Assert::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
  }

  private function get(string $path): Response
  {
    $request = Request::create('http://nginx'.$path);
    $request->setSession($this->session);
    // The firewall reads the session of a visitor who comes back with its cookie only.
    $request->cookies->set($this->session->getName(), 'test');
    $response = $this->kernel->handle($request);
    // The next request starts afresh, as in production.
    $this->boot();

    return $response;
  }

  private function assertSignedIn(Response $response): void
  {
    Assert::assertSame('/admin', $response->headers->get('Location'));
    Assert::assertSame(200, $this->get('/admin')->getStatusCode());
  }

  private function assertRefused(Response $response, string $error): void
  {
    Assert::assertSame('/login', $response->headers->get('Location'));
    Assert::assertSame($error, $this->session->get('_security.last_error')?->getMessageKey());
    Assert::assertFalse($this->session->has('_security_main'));
  }

  private function newVisitor(): void
  {
    $this->session = new Session(new MockArraySessionStorage());
  }

  private function boot(?callable $google = null): void
  {
    if (isset($this->kernel)) {
      $this->kernel->shutdown();
    }
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $container = $this->kernel->getContainer();
    $container->set('app.google_http_client', new MockHttpClient($google ?? static fn () => throw new \LogicException('Google must not be called.')));
    $this->manager = $container->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
  }

  private function createUser(string $email, ?callable $configure = null): int
  {
    $user = new User($email);
    $user->setPassword('kept');
    if ($configure !== null) {
      $configure($user);
    }
    $this->manager->persist($user);
    $this->manager->flush();

    return (int) $user->getId();
  }

  private function user(string $email): ?User
  {
    $this->manager->clear();

    return $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
  }

  private static function encode(string $bytes): string
  {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }
}
