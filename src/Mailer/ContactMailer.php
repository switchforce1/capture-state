<?php

declare(strict_types=1);

namespace App\Mailer;

use App\Translation\UserRuntimeException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Checks a message of the contact form and sends it to CONTACT_EMAIL, with the
 * visitor's address, which is required, as Reply-To.
 */
final class ContactMailer
{
  public const int MAX_NAME_LENGTH = 100;
  public const int MAX_EMAIL_LENGTH = 180;
  public const int MIN_MESSAGE_LENGTH = 10;
  public const int MAX_MESSAGE_LENGTH = 5000;

  public function __construct(
    private readonly MailerInterface $mailer,
    private readonly LoggerInterface $logger,
    private readonly TranslatorInterface $translator,
    #[Autowire(service: 'limiter.contact_ip')]
    private readonly RateLimiterFactoryInterface $ipLimiter,
    #[Autowire(env: 'PASSWORD_RESET_FROM')]
    private readonly string $from,
    #[Autowire(env: 'CONTACT_EMAIL')]
    private readonly string $to,
  ) {
  }

  public function isAvailable(): bool
  {
    return trim($this->to) !== '';
  }

  /**
   * The values as sent, trimmed, and the translation key of the error of each invalid field.
   *
   * @return array{values: array{name: string, email: string, message: string}, errors: array<string, string>}
   */
  public static function validate(string $name, string $email, string $message): array
  {
    $values = [
      // A single line: the name goes into a header.
      'name' => trim((string) preg_replace('/\s+/u', ' ', $name)),
      'email' => trim($email),
      'message' => trim(str_replace("\r\n", "\n", $message)),
    ];
    $errors = [];
    if (mb_strlen($values['name']) > self::MAX_NAME_LENGTH) {
      $errors['name'] = 'contact.name_too_long';
    }
    if (!self::isValidEmail($values['email'])) {
      $errors['email'] = $values['email'] === '' ? 'contact.email_required' : 'error.invalid_email';
    }
    $length = mb_strlen($values['message']);
    if ($length < self::MIN_MESSAGE_LENGTH || $length > self::MAX_MESSAGE_LENGTH) {
      $errors['message'] = 'contact.message_length';
    }

    return ['values' => $values, 'errors' => $errors];
  }

  /**
   * @param array{name: string, email: string, message: string} $values checked by validate()
   *
   * @throws UserRuntimeException when the form is unavailable, used too often or the mail is not delivered
   */
  public function send(array $values, ?string $clientIp): void
  {
    if (!$this->isAvailable()) {
      throw new UserRuntimeException('contact.unavailable');
    }
    if (!$this->ipLimiter->create($clientIp)->consume()->isAccepted()) {
      throw new UserRuntimeException('contact.too_many');
    }

    $sender = $values['name'] !== '' ? $values['name'] : $values['email'];
    try {
      $this->mailer->send((new Email())
        ->from($this->from)
        ->to($this->to)
        ->replyTo(new Address($values['email'], $values['name']))
        ->subject($this->translator->trans('contact.mail_subject', ['name' => $sender]))
        ->text($this->translator->trans('contact.mail_body', [
          'name' => $values['name'] !== '' ? $values['name'] : '-',
          'email' => $values['email'],
          'message' => $values['message'],
        ])));
    } catch (TransportExceptionInterface $exception) {
      $this->logger->error('Contact email delivery failed.', ['exception_class' => $exception::class]);

      throw new UserRuntimeException('contact.send_failed', [], $exception);
    }
  }

  private static function isValidEmail(string $email): bool
  {
    if ($email === '' || strlen($email) > self::MAX_EMAIL_LENGTH || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return false;
    }
    try {
      // The address must also be accepted in the Reply-To header.
      new Address($email);
    } catch (RfcComplianceException) {
      return false;
    }

    return true;
  }
}
