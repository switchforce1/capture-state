<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Ai\ConnectorVault;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\User;
use App\Http\CaptureHttpClient;
use App\Kernel;
use App\Notification\Channel\ChannelMessageFactory;
use App\Notification\Channel\ChannelSender;
use App\Notification\Channel\DigestSender;
use App\Notification\Handler\SendChannelAlertHandler;
use App\Notification\Message\SendChannelAlert;
use App\Notification\ScheduleRunNotifier;
use App\Repository\NotificationChannelRepository as Channels;
use App\Repository\NotificationRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Log\NullLogger;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope as MessengerEnvelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\FunctionalTester;

/**
 * Notification channels: their page, the reports of the runs that reach them on the worker, and the digests.
 */
final class NotificationChannelsCest
{
  private const BASE_URL = 'http://nginx';
  private const MAILDEV = 'http://maildev:1080';
  private const PASSWORD = 'capture-state-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private ConnectorVault $vault;
  private User $user;
  private string $marker;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->vault = new ConnectorVault((string) $_SERVER['AI_CONNECTOR_KEY']);
    $this->marker = 'channels-'.bin2hex(random_bytes(6));
    $this->user = new User($this->marker.'@example.test');
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->manager->persist($this->user);
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM capture_schedule WHERE owner_id = ?', [$this->user->getId()]);
    $this->connection->delete('app_user', ['id' => $this->user->getId()]);
    $this->kernel->shutdown();
  }

  public function channelsAreConfiguredAndTestedFromTheAdmin(FunctionalTester $I): void
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->user->getUserIdentifier(), '_password' => self::PASSWORD]);
    $page = $client->request('GET', self::BASE_URL.'/admin/notification-channels');
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    Assert::assertStringContainsString('X-Capture-State-Signature', $page->filter('#cs-channel-webhook-title')->ancestors()->first()->text());

    // A webhook: its secret is shown once, its URL is sealed and masked.
    $page = $client->submitForm('Ajouter le canal', ['name' => "$this->marker-hook", 'type' => Channels::TYPE_WEBHOOK, 'target' => 'https://unknown.invalid/hooks/secret-token']);
    $secret = $page->filter('[data-cs-channel-secret]')->attr('value');
    Assert::assertStringStartsWith('whsec_', $secret);
    Assert::assertCount(0, $client->request('GET', self::BASE_URL.'/admin/notification-channels')->filter('[data-cs-channel-secret]'));
    $row = $this->connection->fetchAssociative('SELECT id, sealed_target, target_hint, sealed_secret FROM notification_channel WHERE user_id = ? AND type = ?', [$this->user->getId(), Channels::TYPE_WEBHOOK]);
    Assert::assertStringNotContainsString('secret-token', $row['sealed_target'].$row['sealed_secret']);
    Assert::assertSame('https://unknown.invalid/…oken', $row['target_hint']);
    Assert::assertSame($secret, $this->vault->open($row['sealed_secret']));

    // A Slack URL elsewhere than Slack is refused.
    $page = $client->submitForm('Ajouter le canal', ['name' => "$this->marker-slack", 'type' => Channels::TYPE_SLACK, 'target' => 'https://evil.example.test/x']);
    Assert::assertStringContainsString('https://hooks.slack.com/', $page->filter('.alert-danger')->text());

    // An e-mail channel: its test message reaches the mailbox.
    $address = "$this->marker-team@example.test";
    $client->submitForm('Ajouter le canal', ['name' => "$this->marker-mail", 'type' => Channels::TYPE_EMAIL, 'target' => $address, 'digest' => Channels::DIGEST_DAILY]);
    $mailId = (int) $this->connection->fetchOne('SELECT id FROM notification_channel WHERE user_id = ? AND type = ?', [$this->user->getId(), Channels::TYPE_EMAIL]);
    $page = $client->request('GET', self::BASE_URL.'/admin/notification-channels');
    $page = $client->submit($page->filter(sprintf('form[action$="/notification-channels/%d/test"]', $mailId))->form());
    Assert::assertStringContainsString('Message de test envoyé', $page->filter('.alert-success')->text());
    $mails = array_values(array_filter(
      json_decode((string) file_get_contents(self::MAILDEV.'/email'), true, 512, JSON_THROW_ON_ERROR),
      static fn (array $mail): bool => in_array($address, array_column($mail['to'] ?? [], 'address'), true),
    ));
    Assert::assertCount(1, $mails);
    Assert::assertSame('Capture State · Message de test', $mails[0]['subject']);

    // A webhook that cannot be reached says so, on the page and in the list.
    $page = $client->submit($page->filter(sprintf('form[action$="/notification-channels/%d/test"]', $row['id']))->form());
    Assert::assertStringContainsString('n’a pas reçu le message de test', $page->filter('.alert-danger')->text());
    Assert::assertStringContainsString('Dernière erreur', $page->filter('#channel-'.$row['id'])->text());

    // A schedule offers the channels of its owner.
    $form = $client->request('GET', self::BASE_URL.'/admin/capture-schedule/new');
    Assert::assertStringContainsString("$this->marker-mail · E-mail", $form->filter('[name="CaptureSchedule[channelIds][]"]')->ancestors()->first()->ancestors()->text());

    // Deleting goes through its modal's form.
    $page = $client->submit($page->filter(sprintf('form[action$="/notification-channels/%d/delete"]', $row['id']))->form());
    Assert::assertStringContainsString('Canal supprimé', $page->filter('.alert-success')->text());
    Assert::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification_channel WHERE user_id = ?', [$this->user->getId()]));
  }

  public function runReportsReachTheChannelsWithoutFailingTheRun(FunctionalTester $I): void
  {
    $channels = new Channels($this->connection);
    $hook = $this->channel($channels, Channels::TYPE_WEBHOOK, 'https://receiver.example.test/hook', 'whsec_test');
    $disabled = $this->channel($channels, Channels::TYPE_SLACK, 'https://hooks.slack.com/services/x');
    $channels->update($this->user->getId(), $disabled, 'off', null, Channels::DIGEST_NONE, null, false, 'fr');
    $schedule = (new CaptureSchedule())->setName("$this->marker-nightly")->setOwner($this->user)->setCronExpression('@daily')->setTimezone('UTC')
      // 999999: a channel of nobody, or of someone else, is ignored.
      ->setChannelIds([$hook, $disabled, 999999]);
    $this->manager->persist($schedule);
    $run = new CaptureScheduleRun($schedule, false, new \DateTimeImmutable());
    $run->finish(CaptureSchedule::STATUS_FAILED, "Aucune capture\nLa source a échoué", new \DateTimeImmutable());
    $this->manager->persist($run);
    $this->manager->flush();

    $bus = new class implements MessageBusInterface {
      /** @var list<object> */
      public array $messages = [];

      public function dispatch(object $message, array $stamps = []): MessengerEnvelope
      {
        $this->messages[] = $message;

        return new MessengerEnvelope($message);
      }
    };
    $notifier = new ScheduleRunNotifier(new NotificationRepository($this->connection), new NullLogger(), $channels, $bus);
    Assert::assertTrue($notifier->notify($run));
    Assert::assertEquals([new SendChannelAlert($hook, $run->getId())], $bus->messages);

    // The receiver refuses: the error is recorded on the channel, nothing is thrown.
    $received = [];
    $handler = $this->alertHandler($channels, new MockResponse('down', ['http_code' => 503]), $received);
    Assert::assertFalse($handler(new SendChannelAlert($hook, $run->getId())));
    Assert::assertStringContainsString('HTTP 503', (string) $this->connection->fetchOne('SELECT last_error FROM notification_channel WHERE id = ?', [$hook]));

    $handler = $this->alertHandler($channels, new MockResponse('ok'), $received);
    Assert::assertTrue($handler(new SendChannelAlert($hook, $run->getId())));
    $state = $this->connection->fetchAssociative('SELECT last_error, last_sent_at FROM notification_channel WHERE id = ?', [$hook]);
    Assert::assertNull($state['last_error']);
    Assert::assertNotNull($state['last_sent_at']);
    $event = json_decode($received[1]['body'], true);
    Assert::assertSame('schedule_run.finished', $event['event']);
    Assert::assertSame('failed', $event['data']['run']['status']);
    Assert::assertStringEndsWith('/admin/capture-schedule/'.$schedule->getId().'#run-'.$run->getId(), $event['data']['run']['url']);
    Assert::assertContains('X-Capture-State-Signature: '.ChannelSender::signature('whsec_test', (int) $received[1]['timestamp'], $received[1]['body']), $received[1]['headers']);
    // A disabled channel receives nothing, even asked directly.
    Assert::assertFalse($handler(new SendChannelAlert($disabled, $run->getId())));
  }

  public function digestsSumUpThePeriod(FunctionalTester $I): void
  {
    $channels = new Channels($this->connection);
    $id = $this->channel($channels, Channels::TYPE_EMAIL, "$this->marker@example.test", null, Channels::DIGEST_DAILY);
    $schedule = (new CaptureSchedule())->setName("$this->marker-api")->setOwner($this->user)->setCronExpression('@daily')->setTimezone('UTC');
    $this->manager->persist($schedule);
    foreach ([CaptureSchedule::STATUS_SUCCESS, CaptureSchedule::STATUS_CHECKS_FAILED, CaptureSchedule::STATUS_SUCCESS] as $status) {
      $run = new CaptureScheduleRun($schedule, false, new \DateTimeImmutable('-2 hours'));
      $run->finish($status, $status === CaptureSchedule::STATUS_SUCCESS ? '1 capture' : "1 capture\nRègle « total > 0 » non respectée", new \DateTimeImmutable('-1 hour'));
      $this->manager->persist($run);
    }
    $this->manager->flush();

    $mails = [];
    $digests = $this->digestSender($channels, $mails);
    $channel = array_values(array_filter($channels->digestChannels(Channels::DIGEST_DAILY), static fn (array $row): bool => (int) $row['id'] === $id))[0];
    Assert::assertTrue($digests->sendOne($channel, Channels::DIGEST_DAILY));

    /** @var Email $mail */
    $mail = $mails[0];
    Assert::assertSame('Capture State · Résumé du jour : 3 exécutions, 1 problème', $mail->getSubject());
    $text = $mail->getTextBody();
    Assert::assertStringContainsString('- Réussie : 2', $text);
    Assert::assertStringContainsString("1 exécution à examiner :\n- $this->marker-api : Vérifications échouées", $text);
    Assert::assertStringContainsString('Règle « total > 0 » non respectée', $text);
    Assert::assertStringContainsString('/admin/capture-schedule/'.$schedule->getId().'#run-', $text);

    // The next digest starts where this one ended: nothing new, nothing sent.
    $channel = array_values(array_filter($channels->digestChannels(Channels::DIGEST_DAILY), static fn (array $row): bool => (int) $row['id'] === $id))[0];
    Assert::assertNotNull($channel['last_digest_at']);
    Assert::assertFalse($digests->sendOne($channel, Channels::DIGEST_DAILY));
    Assert::assertCount(1, $mails);
  }

  private function channel(Channels $channels, string $type, string $target, ?string $secret = null, string $digest = Channels::DIGEST_NONE): int
  {
    return $channels->create($this->user->getId(), "$this->marker-$type", $type, $this->vault->seal($target), $target, $secret === null ? null : $this->vault->seal($secret), $digest, null, 'fr');
  }

  /** @param list<array<string, mixed>> $received */
  private function alertHandler(Channels $channels, MockResponse $response, array &$received): SendChannelAlertHandler
  {
    $container = $this->kernel->getContainer();
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use ($response, &$received): MockResponse {
      $timestamp = null;
      foreach ($options['headers'] as $line) {
        if (str_starts_with($line, 'X-Capture-State-Timestamp: ')) {
          $timestamp = substr($line, strlen('X-Capture-State-Timestamp: '));
        }
      }
      $received[] = ['url' => $url, 'body' => $options['body'], 'headers' => $options['headers'], 'timestamp' => $timestamp];

      return $response;
    });
    $sender = new ChannelSender(new CaptureHttpClient($client, '', static fn (): array => ['93.184.216.34']), $this->mailer($unused), $this->vault, new MockClock(), 'no-reply@capture-state.test');

    return new SendChannelAlertHandler($this->manager, $channels, $this->messages(), $sender, $container->get('translator'), new MockClock(), new NullLogger());
  }

  /** @param list<RawMessage> $mails */
  private function digestSender(Channels $channels, array &$mails): DigestSender
  {
    $sender = new ChannelSender(new MockHttpClient(), $this->mailer($mails), $this->vault, new MockClock(), 'no-reply@capture-state.test');

    return new DigestSender($channels, $sender, $this->messages(), $this->kernel->getContainer()->get('translator'), new MockClock(), new NullLogger());
  }

  private function messages(): ChannelMessageFactory
  {
    $container = $this->kernel->getContainer();

    return new ChannelMessageFactory($container->get('translator'), $container->get('router'), new MockClock(), 'http://localhost:8099');
  }

  /** @param list<RawMessage>|null $mails */
  private function mailer(?array &$mails): MailerInterface
  {
    $mails ??= [];

    return new class($mails) implements MailerInterface {
      /** @param list<RawMessage> $mails */
      public function __construct(private array &$mails)
      {
      }

      public function send(RawMessage $message, ?Envelope $envelope = null): void
      {
        $this->mails[] = $message;
      }
    };
  }
}
