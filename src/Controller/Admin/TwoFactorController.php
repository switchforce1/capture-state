<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLog;
use App\Entity\User;
use App\Translation\TranslatesMessages;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Two-factor authentication, turned on by each user: a TOTP secret, shown as a QR code and confirmed
 * with a first code before it is saved (sealed), and backup codes shown once. Turning it off, or
 * drawing new backup codes, asks for a current code. Each change is in the audit log.
 */
#[AdminRoute('/security/two-factor', name: 'two_factor')]
final class TwoFactorController extends AbstractController
{
  use TranslatesMessages;

  /** Session keys: the secret being set up, and the backup codes to show once. */
  private const string PENDING = 'two_factor_pending';
  private const string CODES = 'two_factor_codes';

  public function __construct(
    private readonly TotpAuthenticatorInterface $totp,
    private readonly EntityManagerInterface $entityManager,
    private readonly AuditLog $audit,
    #[Autowire(service: 'limiter.two_factor')]
    private readonly RateLimiterFactoryInterface $limiter,
  ) {
  }

  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(Request $request, #[CurrentUser] User $user): Response
  {
    $session = $request->getSession();
    $pending = $user->isTotpAuthenticationEnabled() ? null : $session->get(self::PENDING);
    $setup = null;
    if (is_string($pending)) {
      $uri = $this->totp->getQRContent(self::candidate($user, $pending));
      $setup = [
        'secret' => trim(chunk_split($pending, 4, ' ')),
        // Drawn on the server: the secret never reaches another site.
        'qr' => (new Builder(writer: new SvgWriter(), data: $uri, size: 220, margin: 8))->build()->getDataUri(),
      ];
    }
    // Shown once: forgotten as soon as the page is rendered.
    $codes = $session->remove(self::CODES);

    return $this->render('admin/security/two_factor.html.twig', [
      'enabled' => $user->isTotpAuthenticationEnabled(),
      'remaining' => $user->countBackupCodes(),
      'setup' => $setup,
      'codes' => is_array($codes) ? $codes : null,
    ])->setPrivate()->setMaxAge(0);
  }

  /** Draws a secret, kept in the session until a first code confirms it. */
  #[AdminRoute('/start', name: 'start', options: ['methods' => ['POST']])]
  public function start(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request);
    if (!$user->isTotpAuthenticationEnabled()) {
      $request->getSession()->set(self::PENDING, $this->totp->generateSecret());
    }

    return $this->back();
  }

  #[AdminRoute('/confirm', name: 'confirm', options: ['methods' => ['POST']])]
  public function confirm(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request);
    $pending = $request->getSession()->get(self::PENDING);
    if ($user->isTotpAuthenticationEnabled() || !is_string($pending)) {
      return $this->back();
    }
    if (!$this->attempt($user) || !$this->totp->checkCode(self::candidate($user, $pending), $request->request->getString('code'))) {
      $this->flash('danger', 'two_factor.flash.invalid_code');

      return $this->back();
    }
    $codes = self::drawBackupCodes();
    $user->enableTotp($pending, $codes);
    $this->entityManager->flush();
    $request->getSession()->remove(self::PENDING);
    $request->getSession()->set(self::CODES, $codes);
    $this->audit->record(AuditLog::TWO_FACTOR_ENABLED, 'user', $user->getId(), $user->getUserIdentifier());
    $this->flash('success', 'two_factor.flash.enabled');

    return $this->back();
  }

  #[AdminRoute('/cancel', name: 'cancel', options: ['methods' => ['POST']])]
  public function cancel(Request $request): Response
  {
    $this->checkToken($request);
    $request->getSession()->remove(self::PENDING);

    return $this->back();
  }

  /** New backup codes, the old ones dropped: with a current code from the app. */
  #[AdminRoute('/backup-codes', name: 'backup_codes', options: ['methods' => ['POST']])]
  public function renewBackupCodes(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request);
    if (!$user->isTotpAuthenticationEnabled() || !$this->attempt($user) || !$this->totp->checkCode($user, $request->request->getString('code'))) {
      $this->flash('danger', 'two_factor.flash.invalid_code');

      return $this->back();
    }
    $codes = self::drawBackupCodes();
    $user->setBackupCodes($codes);
    $this->entityManager->flush();
    $request->getSession()->set(self::CODES, $codes);
    $this->flash('success', 'two_factor.flash.new_codes');

    return $this->back();
  }

  /** Turns it off, with a current code or a backup code. */
  #[AdminRoute('/disable', name: 'disable', options: ['methods' => ['POST']])]
  public function disable(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request);
    $code = $request->request->getString('code');
    if (!$user->isTotpAuthenticationEnabled() || !$this->attempt($user) || !($this->totp->checkCode($user, $code) || $user->isBackupCode($code))) {
      $this->flash('danger', 'two_factor.flash.invalid_code');

      return $this->back();
    }
    $user->disableTotp();
    $this->entityManager->flush();
    $this->audit->record(AuditLog::TWO_FACTOR_DISABLED, 'user', $user->getId(), $user->getUserIdentifier());
    $this->flash('success', 'two_factor.flash.disabled');

    return $this->back();
  }

  /** @return list<string> ten codes such as 4F7K-9QXM, from an alphabet without look-alikes */
  public static function drawBackupCodes(): array
  {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codes = [];
    while (count($codes) < User::BACKUP_CODES) {
      $code = '';
      for ($i = 0; $i < 8; ++$i) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
      }
      $codes[] = substr($code, 0, 4).'-'.substr($code, 4);
    }

    return array_values(array_unique($codes));
  }

  /** The user with the secret being set up, to check its first code without saving it. */
  private static function candidate(User $user, string $secret): TwoFactorInterface
  {
    return new class($user->getUserIdentifier(), $secret) implements TwoFactorInterface {
      public function __construct(private readonly string $name, private readonly string $secret)
      {
      }

      public function isTotpAuthenticationEnabled(): bool
      {
        return true;
      }

      public function getTotpAuthenticationUsername(): string
      {
        return $this->name;
      }

      public function getTotpAuthenticationConfiguration(): TotpConfigurationInterface
      {
        return User::totpConfiguration($this->secret);
      }
    };
  }

  /** At most a few codes a minute per user, so that six digits cannot be guessed here. */
  private function attempt(User $user): bool
  {
    return $this->limiter->create('user-'.$user->getId())->consume()->isAccepted();
  }

  private function back(): Response
  {
    return $this->redirectToRoute('admin_two_factor_index', status: Response::HTTP_SEE_OTHER);
  }

  private function checkToken(Request $request): void
  {
    if (!$this->isCsrfTokenValid('two_factor', $request->request->getString('_token'))) {
      throw $this->createAccessDeniedException();
    }
  }
}
