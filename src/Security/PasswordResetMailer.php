<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PasswordResetMailer
{
  public function __construct(
    private readonly EntityManagerInterface $manager,
    private readonly AccountLinkGenerator $links,
    private readonly MailerInterface $mailer,
    private readonly LoggerInterface $logger,
    private readonly TranslatorInterface $translator,
    #[Autowire(service: 'limiter.password_reset_ip')]
    private readonly RateLimiterFactoryInterface $ipLimiter,
    #[Autowire(service: 'limiter.password_reset_email')]
    private readonly RateLimiterFactoryInterface $emailLimiter,
    #[Autowire(env: 'PASSWORD_RESET_FROM')]
    private readonly string $from,
    #[Autowire(env: 'PASSWORD_RESET_BASE_URL')]
    private readonly string $baseUrl,
  ) {
  }

  public function send(string $email, ?string $clientIp): void
  {
    if (!$this->ipLimiter->create($clientIp)->consume()->isAccepted()
      || !$this->emailLimiter->create($email)->consume()->isAccepted()) {
      return;
    }

    $user = $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
    if ($user === null) {
      return;
    }

    $link = $this->links->generate($this->baseUrl, $email, $user);
    try {
      $this->mailer->send((new Email())
        ->from($this->from)
        ->to($email)
        // Written in the language of the request that asks for the reset.
        ->subject($this->translator->trans('account.reset_subject'))
        ->text($this->translator->trans('account.reset_body', ['link' => $link])));
    } catch (TransportExceptionInterface $exception) {
      $this->logger->error('Password reset email delivery failed.', ['exception_class' => $exception::class]);
    }
  }
}
