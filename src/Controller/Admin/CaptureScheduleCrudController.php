<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\CaptureSchedule;
use App\Entity\User;
use App\Scheduler\Message\RunCaptureSchedule;
use App\Translation\TranslatesMessages;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TimezoneField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class CaptureScheduleCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  public static function getEntityFqcn(): string
  {
    return CaptureSchedule::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('entity.capture_schedule.singular')
      ->setEntityLabelInPlural('entity.capture_schedule.plural')
      ->setDefaultSort(['nextRunAt' => 'ASC'])
      // Renders "Run now" as a POST form with its CSRF token in the row menu.
      ->overrideTemplate('crud/index', 'admin/source/index.html.twig');
  }

  public function createEntity(string $entityFqcn): CaptureSchedule
  {
    /** @var User $user */
    $user = $this->getUser();

    return new CaptureSchedule()->setOwner($user);
  }

  public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    if ($entityInstance instanceof CaptureSchedule) {
      $entityInstance->planNextRun();
    }
    parent::persistEntity($entityManager, $entityInstance);
  }

  public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    // The expression, the time zone or the switch may have changed.
    if ($entityInstance instanceof CaptureSchedule) {
      $entityInstance->planNextRun();
    }
    parent::updateEntity($entityManager, $entityInstance);
  }

  public function configureActions(Actions $actions): Actions
  {
    $runNow = Action::new('runNow', 'action.run_schedule_now')
      ->setIcon('fa fa-play')
      ->setTemplatePath('admin/security/capture_action.html.twig')
      ->linkToCrudAction('runNow');
    $captures = Action::new('scheduleCaptures', 'action.view_snapshots')
      ->setIcon('fa fa-layer-group')
      ->linkToRoute('admin_source_group_snapshot_index', static fn (CaptureSchedule $schedule): array => RelatedListLink::filter('sourceGroup', $schedule->getSourceGroup()->getId()));

    return parent::configureActions($actions)
      ->add(Crud::PAGE_INDEX, $runNow)
      ->add(Crud::PAGE_DETAIL, $runNow)
      ->add(Crud::PAGE_DETAIL, $captures);
  }

  #[AdminRoute('/{id}/run-now', name: 'run_now', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function runNow(AdminContext $adminContext, MessageBusInterface $bus)
  {
    $id = $adminContext->getRequest()->attributes->get('id');
    // Loaded through the capture_access filter: only the schedules of accessible collections.
    $schedule = $this->container->get('doctrine')
      ->getRepository(CaptureSchedule::class)
      ->find($id) ?? throw $this->createNotFoundException();

    $bus->dispatch(new RunCaptureSchedule($schedule->getId(), manual: true));
    $this->flash('success', 'flash.schedule_queued', ['name' => $schedule->getName()]);

    return $this->redirect($this->container->get(AdminUrlGenerator::class)
      ->setController(self::class)
      ->setAction(Action::INDEX)
      ->generateUrl());
  }

  public function configureFilters(Filters $filters): Filters
  {
    return $filters
      ->add(TextFilter::new('name', 'field.name'))
      ->add(EntityFilter::new('sourceGroup', 'field.source_group'));
  }

  public function configureFields(string $pageName): iterable
  {
    yield TextField::new('name', 'field.name');
    yield AssociationField::new('sourceGroup', 'field.source_group')
      ->setRequired(true);
    yield TextField::new('cronExpression', 'field.schedule_cron')
      ->setHelp('field.schedule_cron_help');
    yield TimezoneField::new('timezone', 'field.schedule_timezone')
      ->hideOnIndex();
    yield BooleanField::new('enabled', 'field.schedule_enabled');
    yield BooleanField::new('compareWithPrevious', 'field.schedule_compare')
      ->setHelp('field.schedule_compare_help')
      ->renderAsSwitch(false);

    if ($pageName === Crud::PAGE_INDEX || $pageName === Crud::PAGE_DETAIL) {
      yield DateTimeField::new('nextRunAt', 'field.schedule_next_run');
      yield DateTimeField::new('lastRunAt', 'field.schedule_last_run');
      yield ChoiceField::new('lastStatus', 'field.schedule_last_status')
        ->setChoices([
          'schedule.status.success' => CaptureSchedule::STATUS_SUCCESS,
          'schedule.status.partial' => CaptureSchedule::STATUS_PARTIAL,
          'schedule.status.failed' => CaptureSchedule::STATUS_FAILED,
        ])
        ->renderAsBadges([
          CaptureSchedule::STATUS_SUCCESS => 'success',
          CaptureSchedule::STATUS_PARTIAL => 'warning',
          CaptureSchedule::STATUS_FAILED => 'danger',
        ]);
    }
    if ($pageName === Crud::PAGE_DETAIL) {
      yield TextareaField::new('lastMessage', 'field.schedule_last_message');
      yield AssociationField::new('lastGroupSnapshot', 'field.group_snapshot');
      yield TextField::new('owner.email', 'field.owner');
      yield DateTimeField::new('createdAt', 'field.created_at');
    }
  }
}
