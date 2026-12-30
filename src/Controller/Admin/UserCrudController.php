<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\User;
use App\Identifier\Uuids;
use App\Security\AccountManager;
use App\Security\AccountVoter;
use App\Translation\TranslatesMessages;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\BatchActionDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The accounts, for application administrators only: a list to sign in as one of them, disable, enable
 * or delete them, one by one or the selected ones (AccountVoter, AccountManager).
 */
#[IsGranted(User::ROLE_ADMINISTRATOR)]
final class UserCrudController extends AbstractCrudController
{
  use TranslatesMessages;

  private const string DISABLE = 'disable';
  private const string ENABLE = 'enable';
  private const string DELETE = 'remove';

  public function __construct(
    private readonly AccountManager $accounts,
    private readonly EntityManagerInterface $entityManager,
  ) {
  }

  public static function getEntityFqcn(): string
  {
    return User::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('entity.user.singular')
      ->setEntityLabelInPlural('entity.user.plural')
      // Never the password hash nor the two-factor secret.
      ->setSearchFields(['email'])
      ->setDefaultSort(['email' => 'ASC'])
      // In a dropdown, EasyAdmin renders links, not the forms of capture_action.html.twig.
      ->showEntityActionsInlined()
      ->setDefaultRowAction(null);
  }

  public function configureFields(string $pageName): iterable
  {
    yield TextField::new('email', 'user_list.email');
    yield BooleanField::new('enabled', 'user_list.enabled')->renderAsSwitch(false);
    yield BooleanField::new('administrator', 'user_list.administrator')->renderAsSwitch(false);
    yield Field::new('id', 'user_list.access')
      ->setSortable(false)
      ->setTemplatePath('admin/field/impersonate.html.twig');
  }

  public function configureActions(Actions $actions): Actions
  {
    $actions = parent::configureActions($actions)
      ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::DETAIL, Action::BATCH_DELETE);
    foreach ([self::ENABLE => 'fa fa-user-check', self::DISABLE => 'fa fa-user-slash', self::DELETE => 'fa fa-trash'] as $name => $icon) {
      $actions->add(Crud::PAGE_INDEX, Action::new($name, "user_list.action.$name")
        ->setIcon($icon)
        ->setTemplatePath('admin/security/capture_action.html.twig')
        ->askConfirmation(
          static fn (User $user): TranslatableMessage => new TranslatableMessage("user_list.confirm.$name", ['user' => $user->getUserIdentifier()]),
          new TranslatableMessage("user_list.action.$name"),
        )
        ->displayIf(fn (User $user): bool => match ($name) {
          self::ENABLE => !$user->isEnabled(),
          self::DISABLE => $user->isEnabled() && $this->isGranted(AccountVoter::MANAGE, $user),
          self::DELETE => $this->isGranted(AccountVoter::MANAGE, $user),
        })
        ->linkToCrudAction($name));
      $batch = Action::new($name.'Selected', "user_list.action.$name")
        ->setIcon($icon)
        ->setHtmlAttributes(['data-batch-action-confirm-message' => new TranslatableMessage("user_list.confirm_selected.$name")])
        ->linkToCrudAction($name.'Selected');
      $actions->addBatchAction($name === self::DELETE ? $batch->asDangerAction() : $batch);
    }

    return $actions;
  }

  #[AdminRoute('/{entityId}/enable', name: 'enable', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function enable(AdminContext $context): Response
  {
    return $this->apply(self::ENABLE, [$context->getEntity()->getInstance()]);
  }

  #[AdminRoute('/{entityId}/disable', name: 'disable', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function disable(AdminContext $context): Response
  {
    return $this->apply(self::DISABLE, [$context->getEntity()->getInstance()]);
  }

  #[AdminRoute('/{entityId}/remove', name: 'remove', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function remove(AdminContext $context): Response
  {
    return $this->apply(self::DELETE, [$context->getEntity()->getInstance()]);
  }

  #[AdminRoute('/enable-selected', name: 'enable_selected', options: ['methods' => ['POST']])]
  public function enableSelected(BatchActionDto $batch): Response
  {
    return $this->apply(self::ENABLE, $this->selected(self::ENABLE, $batch));
  }

  #[AdminRoute('/disable-selected', name: 'disable_selected', options: ['methods' => ['POST']])]
  public function disableSelected(BatchActionDto $batch): Response
  {
    return $this->apply(self::DISABLE, $this->selected(self::DISABLE, $batch));
  }

  #[AdminRoute('/remove-selected', name: 'remove_selected', options: ['methods' => ['POST']])]
  public function removeSelected(BatchActionDto $batch): Response
  {
    return $this->apply(self::DELETE, $this->selected(self::DELETE, $batch));
  }

  /** @return list<User> */
  private function selected(string $action, BatchActionDto $batch): array
  {
    if ($batch->getEntityFqcn() !== User::class || !$this->isCsrfTokenValid("ea-batch-action-{$action}Selected-".User::class, $batch->getCsrfToken())) {
      throw $this->createAccessDeniedException();
    }

    return $this->entityManager->getRepository(User::class)->findBy(['uuid' => array_values(array_filter($batch->getEntityIds(), Uuids::isValid(...)))], ['email' => 'ASC']);
  }

  /**
   * Does what it can, and names the accounts left as they were, with the reason.
   *
   * @param list<User> $users
   */
  private function apply(string $action, array $users): Response
  {
    $done = 0;
    $refused = [];
    foreach ($users as $user) {
      if ($action !== self::ENABLE && !$this->isGranted(AccountVoter::MANAGE, $user)) {
        $refused['protected'][] = $user->getUserIdentifier();
      } elseif ($action !== self::DELETE) {
        $this->accounts->setEnabled($user, $action === self::ENABLE);
        ++$done;
      } elseif ($this->accounts->delete($user)) {
        ++$done;
      } else {
        $refused['owner'][] = $user->getUserIdentifier();
      }
    }
    if ($done > 0) {
      $this->flash('success', "user_list.done.$action", ['count' => $done]);
    }
    foreach ($refused as $reason => $names) {
      $this->flash('warning', "user_list.refused.$reason", ['users' => implode(', ', $names)]);
    }

    return $this->redirectToRoute('admin_user_index', $this->criteria(), Response::HTTP_SEE_OTHER);
  }

  /**
   * The search, sort and page of the list the action comes from.
   *
   * @return array<string, mixed>
   */
  private function criteria(): array
  {
    $from = parse_url((string) $this->container->get('request_stack')->getCurrentRequest()?->headers->get('referer'));
    if (($from['path'] ?? null) !== $this->generateUrl('admin_user_index')) {
      return [];
    }
    parse_str($from['query'] ?? '', $query);

    return array_intersect_key($query, array_flip(['query', 'sort', 'page', 'pageSize']));
  }
}
