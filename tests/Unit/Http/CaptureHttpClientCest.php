<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Builder\SnapshotBuilder;
use App\Entity\Source;
use App\Factory\SnapshotFactory;
use App\Http\CaptureHttpClient;
use App\Translation\UserRuntimeException;
use Codeception\Attribute\DataProvider;
use Codeception\Example;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\Support\UnitTester;

final class CaptureHttpClientCest
{
  /** Host names of the tests and their addresses, instead of the DNS. */
  private const DNS = [
    'api.example.test' => ['93.184.216.34'],
    'internal.example.test' => ['10.1.2.3'],
    'host.docker.internal' => ['172.17.0.1'],
  ];

  /**
   * @return list<array{url: string, host: string}>
   */
  protected function internalUrls(): array
  {
    return [
      ['url' => 'http://127.0.0.1/', 'host' => '127.0.0.1'],
      ['url' => 'http://localhost:8099/admin', 'host' => 'localhost'],
      ['url' => 'http://10.0.0.5/', 'host' => '10.0.0.5'],
      ['url' => 'http://172.18.0.4:5432/', 'host' => '172.18.0.4'],
      ['url' => 'http://192.168.1.1/', 'host' => '192.168.1.1'],
      ['url' => 'http://169.254.169.254/latest/meta-data/', 'host' => '169.254.169.254'],
      ['url' => 'http://[::1]/', 'host' => '[::1]'],
      ['url' => 'http://[fe80::1]/', 'host' => '[fe80::1]'],
      ['url' => 'http://0.0.0.0/', 'host' => '0.0.0.0'],
      ['url' => 'http://internal.example.test/', 'host' => 'internal.example.test'],
    ];
  }

  #[DataProvider('internalUrls')]
  public function refusesTheInternalNetwork(UnitTester $I, Example $example): void
  {
    $sent = false;
    $client = $this->client(static function () use (&$sent): MockResponse {
      $sent = true;

      return new MockResponse('secret');
    });

    $exception = $this->failure(static fn () => $client->request('GET', $example['url'])->getContent());

    $I->assertFalse($sent, $example['url']);
    $I->assertSame($example['host'], CaptureHttpClient::blockedTarget($exception)['host'] ?? null, $exception->getMessage());
  }

  public function letsPublicAddressesThrough(UnitTester $I): void
  {
    $requested = [];
    $client = $this->client(static function (string $method, string $url) use (&$requested): MockResponse {
      $requested[] = $url;

      return new MockResponse('{"ok":true}');
    });

    $I->assertSame('{"ok":true}', $client->request('GET', 'https://api.example.test/data')->getContent());
    $I->assertSame('{"ok":true}', $client->request('GET', 'http://93.184.216.34/')->getContent());
    $I->assertSame(['https://api.example.test/data', 'http://93.184.216.34/'], $requested);
  }

  public function refusesARedirectToTheInternalNetwork(UnitTester $I): void
  {
    $requested = [];
    $client = $this->client(static function (string $method, string $url) use (&$requested): MockResponse {
      $requested[] = $url;

      return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://169.254.169.254/latest/meta-data/']]);
    });

    $exception = $this->failure(static fn () => $client->request('GET', 'http://api.example.test/start')->getContent(false));

    $I->assertSame(['http://api.example.test/start'], $requested);
    $I->assertSame(
      ['host' => '169.254.169.254', 'url' => 'http://169.254.169.254/latest/meta-data/'],
      CaptureHttpClient::blockedTarget($exception),
    );
  }

  public function allowsTheConfiguredHosts(UnitTester $I): void
  {
    $client = $this->client(static fn (): MockResponse => new MockResponse('local'), 'host.docker.internal, 127.0.0.1, 10.0.0.0/8');

    $I->assertSame('local', $client->request('GET', 'http://host.docker.internal:8000/')->getContent());
    $I->assertSame('local', $client->request('GET', 'http://127.0.0.1:8099/')->getContent());
    $I->assertSame('local', $client->request('GET', 'http://internal.example.test/')->getContent());
    // The rest of the internal network stays closed.
    $exception = $this->failure(static fn () => $client->request('GET', 'http://192.168.1.1/')->getContent());
    $I->assertSame('192.168.1.1', CaptureHttpClient::blockedTarget($exception)['host'] ?? null);
  }

  public function refusesProxiesAndUnknownHosts(UnitTester $I): void
  {
    $client = $this->client(static fn (): MockResponse => new MockResponse('ok'));

    $proxy = $this->failure(static fn () => $client->request('GET', 'https://api.example.test/', ['proxy' => 'http://10.0.0.1:3128']));
    $I->assertStringContainsString('"proxy"', $proxy->getMessage());
    $unknown = $this->failure(static fn () => $client->request('GET', 'https://unknown.example.test/'));
    $I->assertSame('Could not resolve host "unknown.example.test".', $unknown->getMessage());
    $I->assertNull(CaptureHttpClient::blockedTarget($unknown));
  }

  public function snapshotBuilderTranslatesTheRefusal(UnitTester $I): void
  {
    $builder = new SnapshotBuilder($this->client(static fn (): MockResponse => new MockResponse('secret')), new SnapshotFactory());
    $source = (new Source())->setLabel('Metadata')->setUrl('http://169.254.169.254/latest/meta-data/');

    $exception = $this->failure(static fn () => $builder->buildSnapshot($source));

    $I->assertInstanceOf(UserRuntimeException::class, $exception);
    $I->assertSame('error.private_network', $exception->getMessage());
    $I->assertSame(
      ['name' => 'Metadata', 'host' => '169.254.169.254', 'url' => 'http://169.254.169.254/latest/meta-data/'],
      $exception->getParameters(),
    );

    $source->setUrl('https://api.example.test/')->setOptions('{"proxy":"http://10.0.0.1:3128"}');
    $exception = $this->failure(static fn () => $builder->buildSnapshot($source));
    $I->assertSame('error.option_forbidden', $exception->getMessage());
  }

  public function pinsTheSymfonyRefusalMessage(UnitTester $I): void
  {
    // blockedTarget() reads this message: a Symfony upgrade that changes it must fail here.
    $exception = $this->failure(fn () => $this->client(static fn (): MockResponse => new MockResponse(''))
      ->request('GET', 'http://10.0.0.1/x')->getContent());
    $I->assertInstanceOf(TransportException::class, $exception);
    $I->assertSame('Host "10.0.0.1" is blocked for "http://10.0.0.1/x".', $exception->getMessage());
  }

  private function client(\Closure $responder, string $allowedHosts = ''): HttpClientInterface
  {
    return new CaptureHttpClient(
      new MockHttpClient($responder),
      $allowedHosts,
      static fn (string $host): array => self::DNS[$host] ?? ($host === 'localhost' ? ['127.0.0.1'] : []),
    );
  }

  private function failure(\Closure $call): \Throwable
  {
    try {
      $call();
    } catch (\Throwable $exception) {
      return $exception;
    }

    throw new \LogicException('The call was expected to fail.');
  }
}
