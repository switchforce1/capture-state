<?php

namespace App\Controller\Admin;

use App\Ai\AiProvider;
use App\Ai\ConnectorTester;
use App\Ai\ConnectorVault;
use App\Entity\User;
use App\Identifier\MapUuid;
use App\Identifier\Uuids;
use App\Repository\AiConnectorRepository;
use App\Translation\TranslatesMessages;
use App\Translation\UserMessageException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[AdminRoute('/settings/ai', name: 'ai_settings')]
final class AiSettingsController extends AbstractController
{
  use TranslatesMessages;

  /** The outcome of the last test, shown once on its connector. */
  private const string TESTED = 'ai_settings.tested';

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
      'tested' => $request->getSession()->remove(self::TESTED),
    ]);
  }

  #[AdminRoute('/new', name: 'new', options: ['methods' => ['GET']])]
  public function new(): Response
  {
    return $this->render('admin/ai/new.html.twig', ['providers' => AiProvider::cases()]);
  }

  #[AdminRoute('/save', name: 'save', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('ai_settings')]
  public function save(Request $request, #[CurrentUser] User $user, ConnectorVault $vault, AiConnectorRepository $repository, Uuids $uuids): Response
  {
    $provider = AiProvider::tryFrom($request->request->getString('provider')) ?? throw $this->createNotFoundException();
    // Empty for a new one; unknown, it is refused like someone else's.
    $uuid = $request->request->getString('connector');
    $id = $uuid === '' ? 0 : $uuids->id('ai_connector', $uuid) ?? throw $this->createNotFoundException();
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
    return $this->redirectToRoute('admin_ai_settings_index', ['connector' => $uuid ?: 'new'], status: 303);
  }

  /** Tests the saved key. The outcome stays on the page, not in a message that fades. */
  #[AdminRoute('/{id}/test', name: 'test', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  #[IsCsrfTokenValid('ai_settings')]
  public function test(
    Request $request,
    #[MapUuid('ai_connector')] int $id,
    #[CurrentUser] User $user,
    ConnectorTester $tester,
    #[Autowire(service: 'limiter.ai_connector_test')] RateLimiterFactoryInterface $limiter,
  ): Response {
    if (!$limiter->create('user-'.$user->getId())->consume()->isAccepted()) {
      $tested = ['passed' => false, 'message' => $this->trans('ai.test.limited')];
    } else {
      try {
        $seconds = $tester->test($user, $id) ?? throw $this->createNotFoundException();
        $tested = ['passed' => true, 'message' => $this->trans('ai.test.passed', ['seconds' => round($seconds, 1)])];
      } catch (UserMessageException $error) {
        $tested = ['passed' => false, 'message' => $this->errorMessage($error)];
      }
    }
    $request->getSession()->set(self::TESTED, $tested + ['id' => $request->attributes->get('id')]);
    $search = trim($request->query->getString('q'));

    return $this->redirectToRoute('admin_ai_settings_index', ($search === '' ? [] : ['q' => $search]) + ['_fragment' => 'connector-'.$request->attributes->get('id')], Response::HTTP_SEE_OTHER);
  }
}
