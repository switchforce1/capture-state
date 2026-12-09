<?php

namespace App\Controller\Admin;

use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Entity\User;
use App\Repository\AiConnectorRepository;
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
  public function index(Request $request, #[CurrentUser] User $user, AiConnectorRepository $repository): Response
  {
    $connectors = $repository->listFor($user);
    $mode = $request->query->get('connector');
    $connector = $connectors[$mode] ?? null;

    return $this->render('admin/ai/settings.html.twig', [
      'providers' => AiProvider::cases(),
      'connectors' => $connectors,
      'connector' => $connector,
      'connectorId' => $connector !== null ? (int) $mode : 0,
      'showForm' => $mode === 'new' || $connector !== null,
    ]);
  }

  #[AdminRoute('/save', name: 'save', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('ai_settings')]
  public function save(Request $request, #[CurrentUser] User $user, ConnectorVault $vault, AiConnectorRepository $repository): Response
  {
    $provider = AiProvider::tryFrom($request->request->getString('provider')) ?? throw $this->createNotFoundException();
    $id = $request->request->getInt('connector');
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
      $name = trim($request->request->getString('name'));
      if ($name === '' || mb_strlen($name) > 100) {
        throw new \DomainException('Donnez un nom de 1 à 100 caractères à cette clé.');
      }
      $repository->save($user, $id, $name, $provider, $model, $sealed, $enabled, $preferred);
      $this->addFlash('success', $id === 0 ? 'Connecteur ajouté.' : 'Connecteur mis à jour.');

      return $this->redirectToRoute('admin_ai_settings_index', status: 303);
    } catch (\DomainException $error) {
      $this->addFlash('warning', $error->getMessage());
    } catch (\RuntimeException) {
      $this->addFlash('warning', 'Enregistrement impossible. Vérifiez la configuration serveur du chiffrement.');
    }
    return $this->redirectToRoute('admin_ai_settings_index', ['connector' => $id ?: 'new'], status: 303);
  }
}
