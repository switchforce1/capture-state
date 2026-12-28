<?php

declare(strict_types=1);

namespace Tests\Functional\Fixtures;

use App\Entity\CaptureSchedule;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\UrlRule;
use App\Entity\User;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Tests\Support\FunctionalTester;

/** The demo data loads once, in a transaction rolled back at the end: the database keeps its own. */
final class DemoFixturesCest
{
  public function loadsTheDemoDataOnce(FunctionalTester $I): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    /** @var EntityManagerInterface $manager */
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $email = 'demo@example.com';
    $members = [
      'Developers' => ['developer1@example.com', 'developer2@example.com'],
      'Product Owners' => ['product1@example.com', 'product2@example.com'],
      'Quality Analyst' => ['quality1@example.com', 'quality2@example.com'],
    ];
    $atlas = [
      'Financial Services' => ['atlas-finance1@example.com', 'atlas-finance2@example.com', 'atlas-finance3@example.com'],
      'Marketing' => ['atlas-marketing1@example.com', 'atlas-marketing2@example.com'],
      'Merchandising' => ['atlas-merchandising1@example.com', 'atlas-merchandising2@example.com', 'atlas-merchandising3@example.com'],
      'Quality Analysts' => ['atlas-quality1@example.com', 'atlas-quality2@example.com'],
      'Supply Chain' => ['atlas-supply1@example.com', 'atlas-supply2@example.com'],
    ];
    $command = new CommandTester((new Application($kernel))->find('hautelook:fixtures:load'));
    $options = ['--append' => true, '--no-bundles' => true];

    $manager->getConnection()->beginTransaction();
    try {
      // The accounts already loaded step aside until the rollback.
      foreach ([$email, 'admin@example.com', 'atlas@example.com', ...array_merge(...array_values($members), ...array_values($atlas))] as $address) {
        $manager->getConnection()->update('app_user', ['email' => 'fixtures-'.bin2hex(random_bytes(6)).'@example.test'], ['email' => $address]);
      }
      Assert::assertSame(0, $command->execute($options));

      $manager->clear();
      $user = $manager->getRepository(User::class)->findOneBy(['email' => $email]);
      Assert::assertNotNull($user);
      Assert::assertTrue(password_verify('cheqgaps-demo', $user->getPassword()));
      Assert::assertFalse($user->isAdministrator());
      Assert::assertTrue($manager->getRepository(User::class)->findOneBy(['email' => 'admin@example.com'])?->isAdministrator());
      $organizations = $manager->getRepository(Organization::class)->findBy(['owner' => $user]);
      Assert::assertCount(1, $organizations);
      Assert::assertSame('MyCompany', $organizations[0]->getName());
      Assert::assertSame($members, $this->members($organizations[0]));
      $groups = $manager->getRepository(SourceGroup::class)->findBy(['owner' => $user], ['name' => 'ASC']);
      Assert::assertSame(['Démo' => 'private', 'Partagée' => 'organization'], array_combine(
        array_map(static fn (SourceGroup $group): string => $group->getName(), $groups),
        array_map(static fn (SourceGroup $group): string => $group->getVisibility(), $groups),
      ));
      $tags = array_filter($manager->getRepository(Tag::class)->findBy([], ['id' => 'DESC'], 6), static fn (Tag $tag): bool => $tag->getOwner() !== null);
      $sharing = [];
      foreach ($tags as $tag) {
        $sharing[$tag->getLabel()] = [$tag->getOrigin(), $tag->isForEveryone(), $tag->getOrganization()?->getName(), $tag->getTeam()?->getName()];
      }
      ksort($sharing);
      Assert::assertSame([
        'catalogue' => ['organization_admin', false, 'Atlas Retail', null],
        'démo' => ['member', false, null, null],
        'développement' => ['member', false, 'MyCompany', 'Developers'],
        'finance' => ['organization_admin', false, 'Atlas Retail', null],
        'mycompany' => ['organization_admin', false, 'MyCompany', null],
        'référence' => ['administrator', true, null, null],
      ], $sharing);
      $restricted = $manager->getRepository(Source::class)->findOneBy(['sourceGroup' => $groups[1], 'label' => 'Commentaires']);
      Assert::assertSame(['team', 'Developers', 'private'], [$restricted->getVisibility(), $restricted->getVisibilityTeams()[0]->getName(), $restricted->getEditing()]);
      $sources = $manager->getRepository(Source::class)->findBy(['sourceGroup' => $groups[0]]);
      Assert::assertCount(3, $sources);
      Assert::assertCount(2, $groups[0]->getSourceGroupSnapshots());
      Assert::assertCount(6, $manager->getRepository(Snapshot::class)->findBy(['source' => $sources]));

      $contents = [];
      foreach ($manager->getRepository(Snapshot::class)->findBy(['source' => $sources]) as $snapshot) {
        Assert::assertNotNull($snapshot->getData());
        Assert::assertSame(strlen($snapshot->getRawData()), $snapshot->getSize());
        $contents[] = $snapshot->getPayloadSnapshot() === null ? 'own' : 'shared';
      }
      Assert::assertSame(['own' => 5, 'shared' => 1], array_count_values($contents));

      $changed = [];
      foreach ($manager->getRepository(Comparison::class)->findBy(['source' => $sources]) as $comparison) {
        $changed[$comparison->getSource()->getLabel()] = $comparison->isChanged();
      }
      ksort($changed);
      Assert::assertSame(['Page d’exemple' => false, 'Tâche' => true, 'Utilisateur' => true], $changed);

      $schedules = $manager->getRepository(CaptureSchedule::class)->findBy(['owner' => $user]);
      Assert::assertCount(1, $schedules);
      Assert::assertFalse($schedules[0]->isEnabled());
      Assert::assertNull($schedules[0]->getNextRunAt());

      $this->checkAtlasRetail($manager, Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(), $atlas);

      // Again: nothing more.
      try {
        $command->execute($options);
        Assert::fail('The demo account was loaded twice.');
      } catch (\LogicException $exception) {
        Assert::assertStringContainsString('existe déjà', $exception->getMessage());
      }
      Assert::assertCount(2, $manager->getRepository(SourceGroup::class)->findBy(['owner' => $user]));
    } finally {
      $manager->getConnection()->rollBack();
      $kernel->shutdown();
    }
  }

  /** @param array<string, list<string>> $members */
  private function checkAtlasRetail(EntityManagerInterface $manager, ValidatorInterface $validator, array $members): void
  {
    $owner = $manager->getRepository(User::class)->findOneBy(['email' => 'atlas@example.com']);
    $organizations = $manager->getRepository(Organization::class)->findBy(['owner' => $owner]);
    Assert::assertCount(1, $organizations);
    Assert::assertSame('Atlas Retail', $organizations[0]->getName());
    Assert::assertSame($members, $this->members($organizations[0]));

    $environments = $manager->getRepository(Environment::class)->findBy(['owner' => $owner]);
    Assert::assertCount(1, $environments);
    Assert::assertSame($organizations[0], $environments[0]->getOrganization());
    Assert::assertCount(0, $validator->validate($environments[0]));

    $collections = [];
    foreach ($manager->getRepository(SourceGroup::class)->findBy(['owner' => $owner], ['name' => 'ASC']) as $group) {
      Assert::assertSame($environments[0], $group->getDefaultEnvironment());
      $teams = array_map(static fn (Team $team): string => $team->getName(), $group->getTeams());
      sort($teams);
      $sources = $manager->getRepository(Source::class)->findBy(['sourceGroup' => $group]);
      $types = [];
      foreach ($sources as $source) {
        Assert::assertCount(0, $validator->validate($source));
        // Every variable of its address is in the environment.
        preg_match_all('/{{(\w+)}}/', $source->getUrl(), $variables);
        Assert::assertSame([], array_diff($variables[1], array_keys($environments[0]->getVariables())));
        $types[] = $source->getTypeCode();
      }
      $types = array_count_values($types);
      ksort($types);
      $collections[$group->getName()] = [$group->getOrganization()?->getName(), $teams, $types];
    }
    Assert::assertSame([
      'Finance' => ['Atlas Retail', ['Financial Services'], ['JSON_URL' => 3, 'XML_URL' => 1]],
      'Logistique' => ['Atlas Retail', ['Supply Chain'], ['JSON_URL' => 2]],
      'Merchandising' => ['Atlas Retail', ['Marketing', 'Merchandising'], ['JSON_URL' => 3, 'WEB_PAGE' => 1]],
      'Recette' => ['Atlas Retail', [], ['WEB_PAGE' => 1]],
    ], $collections);

    $rules = $manager->getRepository(UrlRule::class)->findBy(['organization' => $organizations[0], 'createdBy' => $owner], ['id' => 'DESC']);
    Assert::assertCount(1, $rules);
    Assert::assertSame('Quality Analysts', $rules[0]->getTeam()?->getName());
    $value = $rules[0]->getValue();
    Assert::assertCount(0, $validator->validate($rules[0]));
    Assert::assertSame($value, $rules[0]->getValue());
  }

  /** @return array<string, list<string>> the addresses of each group's members, whose password is checked */
  private function members(Organization $organization): array
  {
    $members = [];
    foreach ($organization->getTeams() as $team) {
      $members[$team->getName()] = $team->getMembers()->map(static fn (User $member): string => $member->getUserIdentifier())->getValues();
      sort($members[$team->getName()]);
      foreach ($team->getMembers() as $member) {
        Assert::assertTrue(password_verify('cheqgaps-demo', $member->getPassword()));
      }
    }

    return $members;
  }
}
