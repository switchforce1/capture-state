<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Ai\ConnectorVault;
use App\Entity\User;
use App\Identifier\MapUuid;
use App\Identifier\Uuids;
use App\Notification\Channel\ChannelMessageFactory;
use App\Notification\Channel\ChannelSender;
use App\Notification\Channel\ChannelTarget;
use App\Repository\AiConnectorRepository;
use App\Repository\NotificationChannelRepository as Channels;
use App\Translation\TranslatesMessages;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The user's notification channels: where the reports of their schedules go besides the bell, and
 * the e-mail digests. The address is sealed once saved; the secret of a webhook is shown once,
 * right after it is generated, like an API token.
 */
#[AdminRoute('/notification-channels', name: 'notification_channels')]
final class NotificationChannelController extends AbstractController
{
  use TranslatesMessages;

  private const string SECRET = 'channel.created_secret';

  public function __construct(
    private readonly Channels $channels,
    private readonly ConnectorVault $vault,
    private readonly AiConnectorRepository $connectors,
    private readonly Uuids $uuids,
  ) {
  }

  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(Request $request, #[CurrentUser] User $user): Response
  {
    // Shown once: the session forgets it as soon as the page is rendered.
    $secret = $request->getSession()->remove(self::SECRET);
    $channels = $this->channels->listFor($user->getId());
    $edit = $channels[$this->uuids->id('notification_channel', $request->query->getString('edit'))] ?? null;

    return $this->render('admin/notification_channel/index.html.twig', [
      'channels' => $channels,
      'edit' => $edit,
      'secret' => is_array($secret) ? $secret : null,
      'types' => Channels::TYPES,
      'digests' => Channels::DIGESTS,
      'connectors' => $this->connectors->listFor($user, true),
      'max' => Channels::MAX_PER_USER,
      'signature_header' => ChannelSender::SIGNATURE_HEADER,
      'timestamp_header' => ChannelSender::TIMESTAMP_HEADER,
    ])->setPrivate()->setMaxAge(0);
  }

  #[AdminRoute('/create', name: 'create', options: ['methods' => ['POST']])]
  public function create(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request);
    $input = $this->input($request, $user);
    $error = $input['error'] ?? ChannelTarget::error($input['type'], $input['target']);
    if ($error === null && $this->channels->count($user->getId()) >= Channels::MAX_PER_USER) {
      $error = 'channel.limit_reached';
    }
    if ($error !== null) {
      $this->flash('danger', $error, ['max' => Channels::MAX_PER_USER]);

      return $this->redirectToRoute('admin_notification_channels_index', status: Response::HTTP_SEE_OTHER);
    }

    $secret = $input['type'] === Channels::TYPE_WEBHOOK ? ChannelSender::newSecret() : null;
    $id = $this->channels->create(
      $user->getId(),
      $input['name'],
      $input['type'],
      $this->vault->seal($input['target']),
      ChannelTarget::hint($input['type'], $input['target']),
      $secret === null ? null : $this->vault->seal($secret),
      $input['digest'],
      $input['connector'],
      $request->getLocale(),
    );
    if ($secret !== null) {
      $request->getSession()->set(self::SECRET, ['id' => $id, 'name' => $input['name'], 'secret' => $secret]);
    }
    $this->flash('success', 'channel.created', ['name' => $input['name']]);

    return $this->redirectToRoute('admin_notification_channels_index', ['_fragment' => 'channel-'.$this->uuids->uuid('notification_channel', $id)], Response::HTTP_SEE_OTHER);
  }

  #[AdminRoute('/{id}/update', name: 'update', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function update(Request $request, #[CurrentUser] User $user, #[MapUuid('notification_channel')] int $id): Response
  {
    $this->checkToken($request);
    $channel = $this->channels->findSealed($user->getId(), $id) ?? throw $this->createNotFoundException();
    $input = $this->input($request, $user, (string) $channel['type']);
    // An empty address keeps the saved one, which the form never shows.
    $error = $input['error'] ?? ($input['target'] === '' ? null : ChannelTarget::error($input['type'], $input['target']));
    if ($error !== null) {
      $this->flash('danger', $error);

      return $this->redirectToRoute('admin_notification_channels_index', ['edit' => $channel['uuid']], Response::HTTP_SEE_OTHER);
    }
    $this->channels->update(
      $user->getId(),
      $id,
      $input['name'],
      $input['target'] === '' ? null : ['sealed_target' => $this->vault->seal($input['target']), 'target_hint' => ChannelTarget::hint($input['type'], $input['target'])],
      $input['digest'],
      $input['connector'],
      $request->request->getBoolean('enabled'),
      $request->getLocale(),
    );
    $this->flash('success', 'channel.updated', ['name' => $input['name']]);

    return $this->redirectToRoute('admin_notification_channels_index', ['_fragment' => 'channel-'.$request->attributes->get('id')], Response::HTTP_SEE_OTHER);
  }

  /** Sends a test message now, so that the user sees at once whether the channel works. */
  #[AdminRoute('/{id}/test', name: 'test', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function test(
    Request $request,
    #[CurrentUser] User $user,
    #[MapUuid('notification_channel')] int $id,
    ChannelSender $sender,
    ChannelMessageFactory $messages,
    ClockInterface $clock,
    #[Autowire(service: 'limiter.channel_test')] RateLimiterFactoryInterface $limiter,
  ): Response {
    $this->checkToken($request);
    $channel = $this->channels->findSealed($user->getId(), $id) ?? throw $this->createNotFoundException();
    if (!$limiter->create('user-'.$user->getId())->consume()->isAccepted()) {
      $this->flash('danger', 'channel.test_limited');
    } else {
      try {
        $sender->send($channel, $messages->forTest((string) $channel['name'], $request->getLocale()));
        $this->channels->recordDelivery($id, $clock->now(), null);
        $this->flash('success', 'channel.test_sent', ['name' => (string) $channel['name']]);
      } catch (\Throwable $exception) {
        $error = $this->errorMessage($exception);
        $this->channels->recordDelivery($id, $clock->now(), $error);
        $this->flash('danger', 'channel.test_failed', ['name' => (string) $channel['name'], 'error' => $error]);
      }
    }

    return $this->redirectToRoute('admin_notification_channels_index', ['_fragment' => 'channel-'.$request->attributes->get('id')], Response::HTTP_SEE_OTHER);
  }

  /** A new signing secret for a webhook: the former one stops being valid at once. */
  #[AdminRoute('/{id}/secret', name: 'secret', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function secret(Request $request, #[CurrentUser] User $user, #[MapUuid('notification_channel')] int $id): Response
  {
    $this->checkToken($request);
    $channel = $this->channels->findSealed($user->getId(), $id) ?? throw $this->createNotFoundException();
    $secret = ChannelSender::newSecret();
    if (!$this->channels->replaceSecret($user->getId(), $id, $this->vault->seal($secret))) {
      throw $this->createNotFoundException();
    }
    $request->getSession()->set(self::SECRET, ['id' => $id, 'name' => (string) $channel['name'], 'secret' => $secret]);

    return $this->redirectToRoute('admin_notification_channels_index', ['_fragment' => 'channel-'.$request->attributes->get('id')], Response::HTTP_SEE_OTHER);
  }

  #[AdminRoute('/{id}/delete', name: 'delete', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function delete(Request $request, #[CurrentUser] User $user, #[MapUuid('notification_channel')] int $id): Response
  {
    $this->checkToken($request);
    if (!$this->channels->delete($user->getId(), $id)) {
      throw $this->createNotFoundException();
    }
    $this->flash('success', 'channel.deleted');

    return $this->redirectToRoute('admin_notification_channels_index', status: Response::HTTP_SEE_OTHER);
  }

  /**
   * @return array{name: string, type: string, target: string, digest: string, connector: ?int, error?: string}
   */
  private function input(Request $request, User $user, ?string $type = null): array
  {
    $type ??= $request->request->getString('type');
    $digest = $request->request->getString('digest', Channels::DIGEST_NONE);
    // Empty for "no synthesis".
    $connector = $this->uuids->id('ai_connector', $request->request->getString('ai_connector'));
    $input = [
      'name' => trim($request->request->getString('name')),
      'type' => $type,
      'target' => trim($request->request->getString('target')),
      // Digests are e-mails.
      'digest' => $type === Channels::TYPE_EMAIL && in_array($digest, Channels::DIGESTS, true) ? $digest : Channels::DIGEST_NONE,
      'connector' => $type === Channels::TYPE_EMAIL && $connector !== null && array_key_exists($connector, $this->connectors->listFor($user, true)) ? $connector : null,
    ];
    if ($input['name'] === '' || mb_strlen($input['name']) > 100) {
      $input['error'] = 'channel.name_invalid';
    } elseif (!in_array($type, Channels::TYPES, true)) {
      $input['error'] = 'channel.type_invalid';
    }

    return $input;
  }

  private function checkToken(Request $request): void
  {
    if (!$this->isCsrfTokenValid('notification_channels', $request->request->getString('_token'))) {
      throw $this->createAccessDeniedException();
    }
  }
}
