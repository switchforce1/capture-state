<?php

namespace App\Controller\Admin;

use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Entity\User;
use App\Repository\AiConnectorRepository;
use App\Translation\TranslatesMessages;
use App\Translation\UserMessageException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[AdminRoute('/settings/ai', name: 'ai_settings')]
final class AiSettingsController extends AbstractController
{
  use TranslatesMessages;

  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(Request $request, #[CurrentUser] User $user, AiConnectorRepository $repository): Response
  {
    $mode = $request->query->getString('connector');
    if ($mode === 'new') {
      return $this->redirectToRoute('admin_ai_settings_new');
    }
    $search = trim($request->query->getString('q'));
    $connectors = $repository->listFor($user);
    if ($search !== '') {
      $connectors = array_filter($connectors, static fn (array $item): bool =>
        mb_stripos($item['name'].' '.AiProvider::from($item['provider'])->label().' '.$item['model'], $search) !== false
      );
    }
    return $this->render('admin/ai/settings.html.twig', [
      'providers' => AiProvider::cases(), 'connectors' => $connectors, 'search' => $search, 'connectorId' => $mode,
    ]);
  }

  #[AdminRoute('/new', name: 'new', options: ['methods' => ['GET']])]
  public function new(): Response
  {
    return $this->render('admin/ai/new.html.twig', ['providers' => AiProvider::cases()]);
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
        throw new UserMessageException('error.invalid_model');
      }
      if (strlen($secret) > 2048 || preg_match('/[[:cntrl:]]/', $secret)) {
        throw new UserMessageException('error.invalid_api_key');
      }
      $sealed = $secret === '' ? null : $vault->seal($secret);
      $name = trim($request->request->getString('name'));
      if ($name === '' || mb_strlen($name) > 100) {
        throw new UserMessageException('error.connector_name_length');
      }
      $repository->save($user, $id, $name, $provider, $model, $sealed, $enabled, $preferred);
      $this->flash('success', $id === 0 ? 'flash.connector_added' : 'flash.connector_updated');

      return $this->redirectToRoute('admin_ai_settings_index', status: 303);
    } catch (\DomainException $error) {
      $this->addFlash('warning', $this->errorMessage($error));
    } catch (\RuntimeException) {
      $this->flash('warning', 'flash.connector_save_failed');
    }
    return $this->redirectToRoute('admin_ai_settings_index', ['connector' => $id ?: 'new'], status: 303);
  }
}
