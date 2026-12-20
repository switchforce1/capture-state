<?php

declare(strict_types=1);

namespace App\Notification\Handler;

use App\Entity\CaptureScheduleRun;
use App\Notification\Channel\ChannelMessageFactory;
use App\Notification\Channel\ChannelSender;
use App\Notification\Message\SendChannelAlert;
use App\Repository\NotificationChannelRepository;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends a run's report to a channel, on the worker: a channel that fails records its error on its
 * page and is not retried, and never fails the run, which finished before.
 */
#[AsMessageHandler]
final class SendChannelAlertHandler
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly NotificationChannelRepository $channels,
    private readonly ChannelMessageFactory $messages,
    private readonly ChannelSender $sender,
    private readonly TranslatorInterface $translator,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
  ) {
  }

  /** @return bool whether the channel accepted the report */
  public function __invoke(SendChannelAlert $message): bool
  {
    // Outside the capture_access filter, as every worker: the run is reached by its id, the channel by its owner.
    $run = $this->entityManager->find(CaptureScheduleRun::class, $message->runId);
    $ownerId = $run?->getSchedule()->getOwner()?->getId();
    $channel = $ownerId === null ? null : $this->channels->findSealed($ownerId, $message->channelId);
    if ($run === null || $channel === null || (int) $channel['enabled'] !== 1) {
      return false;
    }

    try {
      $this->sender->send($channel, $this->messages->forRun($run));
      $this->channels->recordDelivery((int) $channel['id'], $this->clock->now(), null);

      return true;
    } catch (\Throwable $exception) {
      $error = $exception instanceof UserRuntimeException
        ? $exception->trans($this->translator, $run->getSchedule()->getAiLocale())
        : $exception->getMessage();
      $this->logger->warning('Notification channel {channel} refused the report of run {run}: {error}', [
        'channel' => $channel['id'],
        'run' => $run->getId(),
        'error' => $error,
      ]);
      try {
        $this->channels->recordDelivery((int) $channel['id'], $this->clock->now(), $error);
      } catch (\Throwable) {
        // The error is in the log already.
      }

      return false;
    }
  }
}
