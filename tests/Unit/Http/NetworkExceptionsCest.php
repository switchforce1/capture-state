<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Builder\SnapshotBuilder;
use App\Entity\Organization;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Factory\SnapshotFactory;
use App\Http\CaptureHttpClient;
use App\Http\NetworkExceptions;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

/**
 * Network exceptions of an organization: only within the operator's ranges, never
 * the loopback, link-local or cloud metadata, and never from a source's own options.
 */
final class NetworkExceptionsCest
{
  private const DNS = [
    'billing.internal.test' => ['10.20.0.7', '10.99.0.1'],
    'sneaky.internal.test' => ['127.0.0.1'],
  ];

  public function isOffWithoutRanges(UnitTester $I): void
  {
    $exceptions = new NetworkExceptions('');

    $I->assertFalse($exceptions->enabled());
    $I->assertSame(['network_exception.error.disabled', []], $exceptions->problem('10.20.0.7'));
    $I->assertSame([], $exceptions->allowList(['10.20.0.7'], $this->resolve()));
  }

  public function acceptsOnlyEntriesWithinTheRanges(UnitTester $I): void
  {
    $exceptions = new NetworkExceptions('10.20.0.0/16, 100.64.0.0/10, bogus');

    $I->assertSame(['10.20.0.0/16', '100.64.0.0/10'], $exceptions->ranges());
    $I->assertNull($exceptions->problem('10.20.0.7'));
    $I->assertNull($exceptions->problem('10.20.4.0/24'));
    $I->assertNull($exceptions->problem('billing.internal.test'));
    $I->assertSame('network_exception.error.outside', $exceptions->problem('10.21.0.1')[0] ?? null);
    $I->assertSame('network_exception.error.outside', $exceptions->problem('10.0.0.0/8')[0] ?? null, 'Wider than the range.');
    $I->assertSame('network_exception.error.outside', $exceptions->problem('192.168.1.1')[0] ?? null);
    foreach (['127.0.0.1', '169.254.169.254', '100.100.100.200', '::1', 'fe80::1', '0.0.0.0/0', '::/0'] as $blocked) {
      $I->assertSame('network_exception.error.blocked', $exceptions->problem($blocked)[0] ?? null, $blocked);
    }
    foreach (['http://10.20.0.7', '10.20.0.0/33', 'a..b', '-host', 'host_name'] as $invalid) {
      $I->assertSame('network_exception.error.format', $exceptions->problem($invalid)[0] ?? null, $invalid);
    }
    $I->assertSame(['10.20.0.7', 'api.internal'], NetworkExceptions::parse("10.20.0.7\n[10.20.0.7], API.internal.\n"));
  }

  public function letsThroughOnlyTheAddressesWithinTheRanges(UnitTester $I): void
  {
    $exceptions = new NetworkExceptions('10.20.0.0/16');

    $I->assertSame(
      ['10.20.0.7/32', '10.20.1.0/24'],
      $exceptions->allowList(['billing.internal.test', '10.20.1.0/24', 'sneaky.internal.test', '192.168.1.1'], $this->resolve()),
      'Of a host name, only the addresses within a range; nothing for one pointing at the loopback.',
    );
  }

  public function capturesUseTheExceptionsOfTheirOrganization(UnitTester $I): void
  {
    $requested = [];
    $client = new CaptureHttpClient(
      new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
        $requested[] = $url;

        return new MockResponse('{"ok":true}');
      }),
      '',
      $this->resolve(),
      new NetworkExceptions('10.20.0.0/16'),
    );
    $builder = new SnapshotBuilder($client, new SnapshotFactory());
    $owner = new User('owner@example.test');
    $organization = new Organization('Org', $owner);
    $organization->setNetworkExceptions(['billing.internal.test']);
    $group = (new SourceGroup())->setName('Internal');
    $group->setOwner($owner);
    $source = (new Source())->setLabel('Billing')->setUrl('http://billing.internal.test/health');
    $group->addSource($source);

    // Outside an organization, the internal network stays closed.
    $I->assertSame('error.private_network', $this->failure(static fn () => $builder->buildSnapshot($source))->getMessage());

    $group->assignToOrganization($organization);
    $I->assertNotNull($builder->buildSnapshot($source));
    $I->assertSame(['http://billing.internal.test/health'], $requested);

    // A source cannot bring exceptions of its own through its options.
    $other = (new Source())->setLabel('Other')->setUrl('http://10.20.9.9/')
      ->setOptions(json_encode(['extra' => [CaptureHttpClient::EXCEPTIONS => ['10.20.9.9']]]));
    $group->addSource($other);
    $I->assertSame('error.private_network', $this->failure(static fn () => $builder->buildSnapshot($other))->getMessage());
  }

  /** @return \Closure(string): list<string> */
  private function resolve(): \Closure
  {
    return static fn (string $host): array => self::DNS[$host] ?? [];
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
