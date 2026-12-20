<?php

declare(strict_types=1);

namespace Tests\Unit\Environment;

use App\Builder\SnapshotBuilder;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Environment\EnvironmentResolver;
use App\Factory\SnapshotFactory;
use App\Translation\UserRuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

/**
 * Environments: {{name}} substituted in a source's request from its collection's
 * environment, secrets kept on save and masked in what leaves the application.
 */
final class EnvironmentResolverCest
{
  public function substitutesTheVariablesOfTheDefaultEnvironment(UnitTester $I): void
  {
    [$group, $staging, $prod] = $this->group();
    $source = (new Source())
      ->setLabel('Orders')
      ->setUrl('{{ baseUrl }}/orders?v={{version}}')
      ->setHeaders('{"Authorization": "Bearer {{token}}", "X-{{version}}": "on"}')
      ->setBody('{"tenant": "{{tenant}}"}');
    $group->addSource($source);
    $resolver = new EnvironmentResolver();

    // The collection's default environment.
    $request = $resolver->request($source);
    $I->assertSame($staging, $request->environment);
    $I->assertSame('https://staging.example.test/orders?v=2', $request->url);
    $I->assertSame(['Authorization' => 'Bearer s3cr3t-staging', 'X-2' => 'on'], json_decode((string) $request->headers, true));
    $I->assertSame('{"tenant": "acme"}', $request->body);

    $request = $resolver->request($source, $prod);
    $I->assertSame('https://prod.example.test/orders?v=2', $request->url);
    $I->assertSame('Bearer s3cr3t-production', json_decode((string) $request->headers, true)['Authorization']);
    $I->assertSame(['baseUrl', 'version'], EnvironmentResolver::variablesIn($source->getUrl()));

    // Without any environment, a source is sent as it is, unless it uses a variable.
    $plain = (new Source())->setLabel('Plain')->setUrl('https://api.example.test/items');
    (new SourceGroup())->setName('Other')->addSource($plain);
    $I->assertSame('https://api.example.test/items', $resolver->request($plain)->url);
    $I->assertNull($resolver->request($plain)->environment);
    $plain->setUrl('https://github.com/{{gitUser}}');
    try {
      $resolver->request($plain);
      $I->fail('A variable without environment must be refused.');
    } catch (UserRuntimeException $exception) {
      $I->assertSame('environment.error.no_environment', $exception->getMessage());
      $I->assertSame(['variable' => 'gitUser', 'name' => 'Plain'], $exception->getParameters());
    }
    // Any environment may be chosen for it.
    $plain->setUrl('{{baseUrl}}/ping');
    $I->assertSame('https://prod.example.test/ping', $resolver->request($plain, $prod)->url);
  }

  public function isSharedLikeACollection(UnitTester $I): void
  {
    [$owner, $member, $teammate, $stranger, $orgOwner] = [new User('owner@example.test'), new User('member@example.test'), new User('teammate@example.test'), new User('stranger@example.test'), new User('boss@example.test')];
    $organization = new Organization('Acme', $orgOwner);
    $organization->addMember($member);
    $team = new Team('Ops', $organization);
    $team->addMember($teammate);
    // As loaded from the database: the organization lists its groups.
    new \ReflectionProperty(Organization::class, 'teams')->getValue($organization)->add($team);
    $environment = (new Environment())->setName('prod')->setOwner($owner);

    // Its creator only.
    $I->assertSame([true, false, false, false, false], array_map($environment->isSharedWith(...), [$owner, $member, $teammate, $stranger, $orgOwner]));
    // An organization's: its owner, members and the members of its groups.
    $environment->setOrganization($organization);
    $I->assertSame([true, true, true, false, true], array_map($environment->isSharedWith(...), [$owner, $member, $teammate, $stranger, $orgOwner]));
    // A group's: its members and the organization's owner; the group brings its organization.
    $environment->setOrganization(null)->setTeam($team);
    $I->assertSame($organization, $environment->getOrganization());
    $I->assertSame([true, false, true, false, true], array_map($environment->isSharedWith(...), [$owner, $member, $teammate, $stranger, $orgOwner]));
    $I->assertSame('prod (Acme · Ops)', (string) $environment);
    // Another organization leaves the group.
    $environment->setOrganization(new Organization('Other', $orgOwner));
    $I->assertNull($environment->getTeam());
  }

  public function capturesInTheChosenEnvironment(UnitTester $I): void
  {
    [$group, , $prod] = $this->group();
    $source = (new Source())->setLabel('Orders')->setUrl('{{baseUrl}}/orders')->setHeaders('{"Authorization": "Bearer {{token}}"}');
    $group->addSource($source);
    $sent = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
      $sent[] = [$url, $options['headers']];

      return new MockResponse('{"ok": true}', ['response_headers' => ['Content-Type: application/json']]);
    });
    $builder = new SnapshotBuilder($client, new SnapshotFactory());

    $snapshot = $builder->buildSnapshot($source, null, $prod);
    $I->assertSame('https://prod.example.test/orders', $sent[0][0]);
    $I->assertContains('Authorization: Bearer s3cr3t-production', $sent[0][1]);
    $I->assertSame($prod, $snapshot->getEnvironment());
    $I->assertSame('prod', $snapshot->getEnvironmentName());

    // Without a choice, the default environment.
    $I->assertSame('staging', $builder->buildSnapshot($source)->getEnvironmentName());
    $I->assertSame('https://staging.example.test/orders', $sent[1][0]);
  }

  public function refusesAnUnknownVariable(UnitTester $I): void
  {
    [$group] = $this->group();
    $source = (new Source())->setLabel('Orders')->setUrl('https://api.example.test/{{missing}}');
    $group->addSource($source);
    try {
      (new EnvironmentResolver())->request($source);
      $I->fail('An unknown variable must be refused.');
    } catch (UserRuntimeException $exception) {
      $I->assertSame('environment.error.unknown_variable', $exception->getMessage());
      $I->assertSame('missing', $exception->getParameters()['variable']);
      $I->assertSame('staging', $exception->getParameters()['environment']);
    }
  }

  public function masksSecretsOfEveryEnvironment(UnitTester $I): void
  {
    [, $staging, $prod] = $this->group();
    $text = '{"token":"s3cr3t-staging","other":"s3cr3t-production","short":"abc","tenant":"acme"}';

    $I->assertSame('{"token":"{{token}}","other":"{{token}}","short":"abc","tenant":"acme"}', EnvironmentResolver::mask($text, $staging, $prod));
    // Plain variables and values too short to be told apart stay.
    $I->assertSame($text, EnvironmentResolver::mask($text, null));
  }

  public function keepsSavedSecretsWhenTheFormLeavesThemEmpty(UnitTester $I): void
  {
    [, $staging] = $this->group();
    // Secrets are never shown again: their value comes back empty.
    $I->assertContains(['name' => 'token', 'value' => '', 'secret' => true], $staging->getVariableEntries());

    $staging->setVariableEntries([
      ['name' => 'baseUrl', 'value' => 'https://staging2.example.test', 'secret' => false],
      ['name' => 'token', 'value' => '', 'secret' => true],
      ['name' => 'password', 'value' => 'hunter22', 'secret' => true],
      ['name' => '', 'value' => '', 'secret' => false],
    ]);
    $I->assertSame(['baseUrl' => 'https://staging2.example.test'], $staging->getVariables());
    $I->assertSame(['token' => 's3cr3t-staging', 'password' => 'hunter22'], $staging->getSecrets());

    // An invalid entry changes nothing.
    foreach ([
      [['name' => '1st', 'value' => 'x']],
      [['name' => 'a', 'value' => 'x'], ['name' => 'a', 'value' => 'y', 'secret' => true]],
      [['name' => 'fresh', 'value' => '', 'secret' => true]],
    ] as $entries) {
      $staging->setVariableEntries($entries);
      $I->assertSame(['baseUrl' => 'https://staging2.example.test'], $staging->getVariables());
    }
  }

  /** @return array{SourceGroup, Environment, Environment} */
  private function group(): array
  {
    $group = (new SourceGroup())->setName('Shop');
    $staging = (new Environment())->setName('staging')
      ->setVariables(['baseUrl' => 'https://staging.example.test', 'version' => '2', 'tenant' => 'acme'])
      ->setSecrets(['token' => 's3cr3t-staging']);
    $prod = (new Environment())->setName('prod')
      ->setVariables(['baseUrl' => 'https://prod.example.test', 'version' => '2', 'tenant' => 'acme'])
      ->setSecrets(['token' => 's3cr3t-production']);
    $group->setDefaultEnvironment($staging);

    return [$group, $staging, $prod];
  }
}
