<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Repository\NotificationRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** The signed-in user's notifications for the bell of the admin header. */
final class NotificationExtension extends AbstractExtension implements ResetInterface
{
  public const int BELL_SIZE = 6;

  /** @var array{unread: int, latest: list<array<string, mixed>>}|null read once per request: the bell shows in two headers */
  private ?array $bell = null;

  public function __construct(
    private readonly NotificationRepository $notifications,
    private readonly Security $security,
  ) {
  }

  public function getFunctions(): array
  {
    return [new TwigFunction('cs_notifications', $this->bell(...))];
  }

  /** @return array{unread: int, latest: list<array<string, mixed>>}|null null without a signed-in user */
  public function bell(): ?array
  {
    $user = $this->security->getUser();
    if (!$user instanceof User || $user->getId() === null) {
      return null;
    }

    return $this->bell ??= [
      'unread' => $this->notifications->countUnread($user->getId()),
      'latest' => $this->notifications->list($user->getId(), self::BELL_SIZE),
    ];
  }

  public function reset(): void
  {
    $this->bell = null;
  }
}
