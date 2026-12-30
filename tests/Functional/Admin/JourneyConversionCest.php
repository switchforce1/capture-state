<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * A journey in plain language converted to JavaScript from one of its passed tests: the preview,
 * the conversion computed again on the server, the self-repair option, and the repairs shown in the
 * history. The code itself is covered by JourneyScriptConverterCest.
 */
final class JourneyConversionCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $outsider;
  private SourceGroup $group;
  private Source $source;
  private WebJourney $journey;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'convert-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->outsider = new User("$marker-outsider@example.test");
    $this->outsider->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$marker-web")->setUrl('https://example.test/shop')->setTypeCode('WEB_PAGE');
    $this->group->addSource($this->source);
    $this->journey = (new WebJourney())->setName("$marker-journey")->setSource($this->source)
      ->setMode(WebJourney::MODE_AI)->setScript('Connecte-toi puis vérifie le tableau de bord.')->setAiConnectorId(1)->setOwner($this->user);
    foreach ([$this->user, $this->outsider, $this->group, $this->source, $this->journey] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->delete('web_journey', ['id' => $this->journey->getId()]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->kernel->shutdown();
  }

  public function convertsAPassedTestAfterAPreview(FunctionalTester $I): void
  {
    $failed = $this->run(WebJourneyRun::STATUS_FAILED);
    $passed = $this->run(WebJourneyRun::STATUS_PASSED);
    $client = $this->login($this->user);

    // Offered on the passed test only.
    $detail = $client->request('GET', self::BASE_URL.'/admin/web-journey/'.$this->journey->getUuid());
    Assert::assertCount(1, $detail->filter('#run-'.$passed->getUuid().' a.cs-journey-convert'));
    Assert::assertCount(0, $detail->filter('#run-'.$failed->getUuid().' a.cs-journey-convert'));

    $preview = $client->click($detail->filter('#run-'.$passed->getUuid().' a.cs-journey-convert')->link());
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    $code = $preview->filter('.cs-journey-convert-code')->text();
    Assert::assertStringContainsString('page.fill("input[name=\"email\"]", "{{login}}");', $code);
    Assert::assertStringContainsString('page.click("button:text-is(\"Se connecter\")");', $code);

    // A failed test is not converted, whatever is asked.
    $client->request('GET', self::BASE_URL.'/admin/web-journey/'.$this->journey->getUuid().'/runs/'.$failed->getUuid().'/convert');
    Assert::assertStringContainsString('Seul un test réussi', $client->getResponse()->getContent());

    // Posted code is ignored: the server converts the test again.
    $form = $preview->filter('form.cs-journey-convert-form');
    $client->request('POST', $form->attr('action'), [
      '_token' => $form->filter('input[name="_token"]')->attr('value'),
      'self_heal' => '1',
      'script' => 'page.goto("https://evil.test")',
    ]);
    $journey = $this->reload();
    Assert::assertSame(WebJourney::MODE_SCRIPT, $journey->getMode());
    Assert::assertStringContainsString('page.fill("#password", "{{password}}");', (string) $journey->getScript());
    Assert::assertStringNotContainsString('evil.test', (string) $journey->getScript());
    Assert::assertSame('Connecte-toi puis vérifie le tableau de bord.', $journey->getGoal());
    Assert::assertTrue($journey->isSelfHeal());
    Assert::assertSame(1, $journey->getAiConnectorId(), 'The connector stays, for the repairs.');

    // Now in JavaScript: nothing more to convert.
    $detail = $client->request('GET', self::BASE_URL.'/admin/web-journey/'.$this->journey->getUuid());
    Assert::assertCount(0, $detail->filter('a.cs-journey-convert'));
  }

  public function showsTheRepairsAndGuardsThePages(FunctionalTester $I): void
  {
    $this->journey->setMode(WebJourney::MODE_SCRIPT)->setScript('page.fill("input[name=\"login\"]", "x");')->setSelfHeal(true);
    $this->manager->flush();
    $run = new WebJourneyRun($this->journey, $this->user, new \DateTimeImmutable('-1 minute'));
    $run->start(new \DateTimeImmutable('-1 minute'));
    $run->addStep(['index' => 1, 'action' => 'fill', 'target' => 'input « E-mail »', 'value' => 'x', 'note' => 'Le champ s’appelle maintenant email.', 'passed' => true, 'error' => null,
      'url' => null, 'title' => null, 'screenshot' => false, 'selector' => 'input[name="email"]', 'input' => null, 'healed' => 'input[name="login"]']);
    $run->finish(WebJourneyRun::STATUS_PASSED, null, new \DateTimeImmutable());
    $this->manager->persist($run);
    $this->manager->flush();
    Assert::assertSame(1, $run->getHealedCount());

    $client = $this->login($this->user);
    $detail = $client->request('GET', self::BASE_URL.'/admin/web-journey/'.$this->journey->getUuid());
    Assert::assertStringContainsString('1 réparation', $detail->filter('#run-'.$run->getUuid().' summary')->text());
    Assert::assertStringContainsString('input[name="login"]', $detail->filter('#run-'.$run->getUuid().' .cs-journey-step-healed')->text());

    $outsider = $this->login($this->outsider);
    $outsider->request('GET', self::BASE_URL.'/admin/web-journey/'.$this->journey->getUuid().'/runs/'.$run->getUuid().'/convert');
    Assert::assertSame(404, $outsider->getResponse()->getStatusCode());
    $outsider->request('POST', self::BASE_URL.'/admin/web-journey/'.$this->journey->getUuid().'/runs/'.$run->getUuid().'/convert', ['_token' => 'forged']);
    Assert::assertContains($outsider->getResponse()->getStatusCode(), [403, 404]);
  }

  private function run(string $status): WebJourneyRun
  {
    $run = new WebJourneyRun($this->journey, $this->user, new \DateTimeImmutable('-1 minute'));
    $run->start(new \DateTimeImmutable('-1 minute'));
    $step = static fn (int $index, string $action, ?string $selector, ?string $input = null, bool $passed = true): array => [
      'index' => $index, 'action' => $action, 'target' => $selector, 'value' => null, 'note' => null, 'passed' => $passed, 'error' => null,
      'url' => null, 'title' => null, 'screenshot' => false, 'selector' => $selector, 'input' => $input, 'healed' => null,
    ];
    foreach ([
      $step(1, 'goto', null),
      $step(2, 'fill', 'input[name="email"]', '{{login}}'),
      $step(3, 'fill', '#password', '{{password}}'),
      $step(4, 'click', 'button:text-is("Se connecter")'),
      $step(5, 'done', null, null, $status === WebJourneyRun::STATUS_PASSED),
    ] as $item) {
      $run->addStep($item);
    }
    $run->finish($status, null, new \DateTimeImmutable());
    $this->manager->persist($run);
    $this->manager->flush();

    return $run;
  }

  private function reload(): WebJourney
  {
    $this->manager->clear();

    return $this->manager->find(WebJourney::class, $this->journey->getId());
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
