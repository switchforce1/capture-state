<?php

namespace App\Controller\Admin;

use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[AdminRoute('/settings/ai', name: 'ai_settings')]
final class AiSettingsController extends AbstractController
{
  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(#[CurrentUser] User $user): Response
  {
    return $this->render('admin/ai/settings.html.twig', ['providers' => AiProvider::cases(), 'connectors' => $user->connectors()]);
  }

  #[AdminRoute('/save', name: 'save', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('ai_settings')]
  public function save(Request $request, #[CurrentUser] User $user, ConnectorVault $vault, EntityManagerInterface $manager): Response
  {
    $provider = AiProvider::tryFrom($request->request->getString('provider')) ?? throw $this->createNotFoundException();
    $model = trim($request->request->getString('model'));
    $secret = trim($request->request->getString('secret'));
    $request->request->remove('secret');
    $enabled = $request->request->getBoolean('enabled');
    $preferred = $request->request->getBoolean('preferred');
    try {
      if (!preg_match('/^[A-Za-z0-9._:\/-]{1,160}$/D', $model)) {
        throw new \DomainException('Indiquez un identifiant de modèle valide.');
      }
      if (strlen($secret) > 2048 || preg_match('/[[:cntrl:]]/', $secret)) {
        throw new \DomainException('La clé API est invalide.');
      }
      $sealed = $secret === '' ? null : $vault->seal($secret);
      $manager->wrapInTransaction(function () use ($manager, $user, $provider, $model, $sealed, $enabled, $preferred) {
        $manager->refresh($user, LockMode::PESSIMISTIC_WRITE);
        $key = $sealed ?? $user->connectors()[$provider->value]['key'] ?? null;
        if ($key === null) {
          throw new \DomainException('Saisissez une clé API pour configurer ce connecteur.');
        }
        $user->configureConnector($provider->value, $model, $key, $enabled, $preferred);
      });
      $this->addFlash('success', 'Connecteur enregistré.');
    } catch (\DomainException $error) {
      $this->addFlash('warning', $error->getMessage());
    } catch (\RuntimeException) {
      $this->addFlash('warning', 'Enregistrement impossible. Vérifiez la configuration serveur du chiffrement.');
    }
    return $this->redirectToRoute('admin_ai_settings_index', status: 303);
  }
}
