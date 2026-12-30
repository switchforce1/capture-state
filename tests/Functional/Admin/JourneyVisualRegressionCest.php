<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Journey\Visual\ScreenshotDiff;
use App\Journey\Visual\VisualCheck;
use App\Kernel;
use App\Repository\WebJourneyRunRepository;
use App\Repository\WebJourneyScreenshotRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Visual regression of a web journey: each test's screenshots compared with the reference
 * test's or the latest passed one's, a failure beyond the threshold, the before / after
 * on the journey's page, and the reference kept by the pruning.
 */
final class JourneyVisualRegressionCest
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
  private WebJourneyRunRepository $runs;
  private WebJourneyScreenshotRepository $screenshots;
  private VisualCheck $check;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'visual-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->outsider = new User("$marker-outsider@example.test");
    $this->outsider->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$marker-web")->setUrl('https://example.test/shop')->setTypeCode('WEB_PAGE');
    $this->group->addSource($this->source);
    $this->journey = (new WebJourney())->setName("$marker-journey")->setSource($this->source)->setScript('page.goto("/")')
      ->setOwner($this->user)->setVisualCheck(WebJourney::VISUAL_FAIL)->setVisualThreshold(1.0);
    foreach ([$this->user, $this->outsider, $this->group, $this->source, $this->journey] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $this->runs = $this->manager->getRepository(WebJourneyRun::class);
    $this->screenshots = new WebJourneyScreenshotRepository($this->connection);
    $this->check = new VisualCheck($this->runs, $this->screenshots, new ScreenshotDiff());
  }

  public function _after(): void
  {
    $this->connection->delete('web_journey', ['id' => $this->journey->getId()]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->kernel->shutdown();
  }

  public function comparesWithTheLatestPassedTestAndFailsBeyondTheThreshold(FunctionalTester $I): void
  {
    $first = $this->run('-3 minutes', WebJourneyRun::STATUS_PASSED, [self::shot(50), self::shot(50)]);
    // Without an earlier test, nothing to compare.
    Assert::assertFalse($this->check->check($first));
    Assert::assertNull($first->getVisual());

    $same = $this->run('-2 minutes', WebJourneyRun::STATUS_PASSED, [self::shot(50), self::shot(50)]);
    Assert::assertFalse($this->check->check($same));
    Assert::assertSame($first->getId(), $same->getVisual()['baseline']);
    Assert::assertSame([0.0, false], [$same->getVisual()['max'], $same->getVisual()['failed']]);

    // The second page changed: beyond 1 %, the journey fails.
    $changed = $this->run('-1 minute', WebJourneyRun::STATUS_PASSED, [self::shot(50), self::shot(200)]);
    Assert::assertTrue($this->check->check($changed));
    $visual = $changed->getVisual();
    Assert::assertSame($same->getId(), $visual['baseline']);
    Assert::assertTrue($visual['failed']);
    Assert::assertSame(0.0, $changed->getVisualStep(1)['ratio']);
    Assert::assertGreaterThan(10.0, $changed->getVisualStep(2)['ratio']);
    Assert::assertTrue($changed->getVisualStep(2)['diff']);
    Assert::assertStringStartsWith("\xFF\xD8", (string) $this->screenshots->findDiff((int) $changed->getId(), 2));

    // Only reported: the same difference does not fail the test.
    $this->journey->setVisualCheck(WebJourney::VISUAL_REPORT);
    Assert::assertFalse($this->check->check($changed));
    Assert::assertTrue($changed->getVisual()['failed']);
    // Turned off: no comparison at all.
    $this->journey->setVisualCheck(WebJourney::VISUAL_OFF);
    Assert::assertFalse($this->check->check($changed));
    Assert::assertNull($changed->getVisual());
  }

  public function theJourneyPageShowsBeforeAndAfterAndTheReference(FunctionalTester $I): void
  {
    $first = $this->run('-2 minutes', WebJourneyRun::STATUS_PASSED, [self::shot(50)]);
    $changed = $this->run('-1 minute', WebJourneyRun::STATUS_FAILED, [self::shot(200)]);
    $this->check->check($changed);
    $changed->finish(WebJourneyRun::STATUS_FAILED, 'journey.error.visual_regression', new \DateTimeImmutable());
    $this->manager->flush();

    $client = $this->login($this->user);
    $path = '/admin/web-journey/'.$this->journey->getUuid();
    $page = $client->request('GET', self::BASE_URL.$path);
    $run = $page->filter('#run-'.$changed->getUuid());
    Assert::assertStringContainsString('Régression visuelle : une copie d’écran a changé au-delà du seuil de tolérance.', $run->text());
    Assert::assertStringContainsString('Seuil dépassé', $run->filter('.cs-journey-visual')->text());
    $compare = $run->filter('[data-cs-journey-compare]');
    Assert::assertCount(1, $compare);
    Assert::assertStringEndsWith('/runs/'.$first->getUuid().'/steps/1/screenshot', (string) $compare->attr('data-before'));
    Assert::assertStringEndsWith('/runs/'.$changed->getUuid().'/steps/1/diff', (string) $compare->attr('data-diff'));
    Assert::assertCount(1, $page->filter('[data-cs-journey-compare-modal]'));
    Assert::assertCount(0, $page->filter('[data-cs-journey-runs] [data-cs-journey-compare-modal]'));

    $client->request('GET', self::BASE_URL.$compare->attr('data-diff'));
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    Assert::assertSame('image/jpeg', $client->getResponse()->getHeader('Content-Type'));
    // Neither the highlight nor the reference for whoever does not see the journey.
    $outsider = $this->login($this->outsider);
    $outsider->request('GET', self::BASE_URL.$compare->attr('data-diff'));
    Assert::assertSame(404, $outsider->getResponse()->getStatusCode());

    // Accepting the change: the changed test becomes the reference.
    $client->submit($run->filter('.cs-journey-reference')->form());
    Assert::assertSame((string) $changed->getId(), (string) $this->connection->fetchOne('SELECT reference_run_id FROM web_journey WHERE id = ?', [$this->journey->getId()]));
    Assert::assertStringContainsString('Référence', $client->getCrawler()->filter('#run-'.$changed->getUuid().' summary')->text());
    $form = $client->getCrawler()->filter('#run-'.$changed->getUuid().' .cs-journey-reference')->form();
    $outsider->request('POST', $form->getUri(), ['_token' => 'forged']);
    Assert::assertContains($outsider->getResponse()->getStatusCode(), [403, 404]);
    // Again: back to the latest passed test.
    $client->submit($form);
    Assert::assertFalse($this->connection->fetchOne('SELECT reference_run_id FROM web_journey WHERE id = ?', [$this->journey->getId()]) !== null);
  }

  public function thePruningKeepsTheReference(FunctionalTester $I): void
  {
    $reference = $this->run('-1 hour', WebJourneyRun::STATUS_PASSED, [self::shot(50)]);
    $this->journey->setReferenceRun($reference);
    for ($i = 12; $i > 0; --$i) {
      $this->run("-$i minutes", WebJourneyRun::STATUS_PASSED, []);
    }

    $this->runs->prune($this->journey, 10);

    $kept = $this->connection->fetchFirstColumn('SELECT id FROM web_journey_run WHERE journey_id = ?', [$this->journey->getId()]);
    Assert::assertCount(10, $kept);
    Assert::assertContains($reference->getId(), $kept);
  }

  /** @param list<string> $shots one screenshot per step, from 1 */
  private function run(string $when, string $status, array $shots): WebJourneyRun
  {
    $run = new WebJourneyRun($this->journey, $this->user, new \DateTimeImmutable($when));
    foreach ($shots as $i => $shot) {
      $run->addStep(['index' => $i + 1, 'action' => $i === 0 ? 'goto' : 'click', 'target' => null, 'value' => null, 'note' => null, 'passed' => true, 'error' => null, 'url' => null, 'title' => null, 'screenshot' => true]);
    }
    $run->start(new \DateTimeImmutable($when));
    $run->finish($status, null, new \DateTimeImmutable($when));
    $this->manager->persist($run);
    $this->manager->flush();
    foreach ($shots as $i => $shot) {
      $this->screenshots->save((int) $run->getId(), $i + 1, $shot);
    }

    return $run;
  }

  private static function shot(int $blockX): string
  {
    $image = imagecreatetruecolor(320, 200);
    imagefill($image, 0, 0, imagecolorallocate($image, 245, 245, 245));
    imagefilledrectangle($image, $blockX, 40, $blockX + 99, 89, imagecolorallocate($image, 20, 60, 200));
    ob_start();
    imagejpeg($image, null, 80);

    return (string) ob_get_clean();
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
