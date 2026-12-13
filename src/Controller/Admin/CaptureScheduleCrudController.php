<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Builder\CronExpressionBuilder;
use App\Entity\CaptureSchedule;
use App\Entity\User;
use App\Form\CronFrequencyType;
use App\Formatter\CronFormatter;
use App\Formatter\DateTimeFormatter;
use App\Repository\CaptureScheduleRunRepository;
use App\Scheduler\CaptureScheduleLauncher;
use App\Scheduler\LaunchOutcome;
use App\Translation\TranslatesMessages;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TimezoneField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class CaptureScheduleCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  private const HISTORY_LIMIT = 20;

  public function __construct(
    private readonly CaptureScheduleRunRepository $runs,
    private readonly CronFormatter $cronFormatter,
  ) {
  }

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
      ->setFormThemes(['form/cron_frequency.html.twig', '@EasyAdmin/crud/form_theme.html.twig'])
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

  /** The detail page also shows the latest runs, see crud/detail.html.twig. */
  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL) {
      $responseParameters->set('schedule_runs', $this->runs->latest($responseParameters->get('entity')->getInstance(), self::HISTORY_LIMIT));
      $responseParameters->set('schedule_runs_limit', self::HISTORY_LIMIT);
    }

    return $this->addInlineFilters($responseParameters);
  }

  /** Next runs of the frequency being edited, as an HTML fragment for schedule.js. */
  #[AdminRoute('/frequency/preview', name: 'frequency_preview', options: ['methods' => ['GET']])]
  public function frequencyPreview(Request $request): Response
  {
    $values = array_filter($request->query->all(), is_string(...));
    $expression = CronExpressionBuilder::build($values + ['mode' => CronExpressionBuilder::CUSTOM]);
    $timezone = in_array($values['timezone'] ?? '', \DateTimeZone::listIdentifiers(), true) ? $values['timezone'] : 'UTC';

    $runs = [];
    $error = null;
    if ($expression !== '') {
      if (!CronExpressionBuilder::isUsable($expression)) {
        $error = $this->trans('error.schedule_invalid_cron');
      } elseif (CronExpressionBuilder::shortestInterval($expression, CaptureSchedule::MIN_INTERVAL_SECONDS) < CaptureSchedule::MIN_INTERVAL_SECONDS) {
        $error = $this->trans('error.schedule_too_frequent', [
          'max' => CaptureSchedule::MAX_RUNS_PER_HOUR,
          'minutes' => intdiv(CaptureSchedule::MIN_INTERVAL_SECONDS, 60),
        ]);
      } else {
        $runs = CronExpressionBuilder::nextRuns($expression, new \DateTimeZone($timezone), 5);
      }
    }

    return $this->render('admin/schedule/_frequency_preview.html.twig', ['runs' => $runs, 'error' => $error, 'timezone' => $timezone]);
  }

  #[AdminRoute('/{id}/run-now', name: 'run_now', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function runNow(AdminContext $adminContext, CaptureScheduleLauncher $launcher)
  {
    $id = $adminContext->getRequest()->attributes->get('id');
    // Loaded through the capture_access filter: only the schedules of accessible collections.
    $schedule = $this->container->get('doctrine')
      ->getRepository(CaptureSchedule::class)
      ->find($id) ?? throw $this->createNotFoundException();

    match ($launcher->launch($schedule, manual: true)) {
      LaunchOutcome::Queued => $this->flash('success', 'flash.schedule_queued', ['name' => $schedule->getName()]),
      LaunchOutcome::AlreadyActive => $this->flash('warning', 'flash.schedule_already_active', ['name' => $schedule->getName()]),
      LaunchOutcome::LimitReached => $this->flash('warning', 'flash.schedule_limit_reached', [
        'name' => $schedule->getName(),
        'max' => CaptureSchedule::MAX_RUNS_PER_HOUR,
      ]),
    };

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
    $frequency = TextField::new('cronExpression', 'field.schedule_cron');
    yield in_array($pageName, [Crud::PAGE_INDEX, Crud::PAGE_DETAIL], true)
      ? $frequency->formatValue(fn (?string $value): string => $this->cronFormatter->describe((string) $value))
      : $frequency->setFormType(CronFrequencyType::class)->setColumns(12);
    yield TimezoneField::new('timezone', 'field.schedule_timezone')
      ->hideOnIndex();
    yield BooleanField::new('enabled', 'field.schedule_enabled');
    yield BooleanField::new('compareWithPrevious', 'field.schedule_compare')
      ->setHelp('field.schedule_compare_help')
      ->renderAsSwitch(false);

    if ($pageName === Crud::PAGE_INDEX || $pageName === Crud::PAGE_DETAIL) {
      // In the schedule's time zone, to match its frequency. The filters form prepares the fields without a schedule.
      $inTimezone = static fn (?\DateTimeImmutable $date, ?CaptureSchedule $schedule): ?string => $date === null
        ? null
        : DateTimeFormatter::format($date->setTimezone(new \DateTimeZone($schedule->getTimezone())));
      yield DateTimeField::new('nextRunAt', 'field.schedule_next_run')
        ->formatValue(static fn (mixed $value, ?CaptureSchedule $schedule): ?string => $inTimezone($schedule?->getNextRunAt(), $schedule));
      yield DateTimeField::new('lastRunAt', 'field.schedule_last_run')
        ->formatValue(static fn (mixed $value, ?CaptureSchedule $schedule): ?string => $inTimezone($schedule?->getLastRunAt(), $schedule));
      yield TextField::new('lastStatus', 'field.schedule_last_status')
        ->setTemplatePath('admin/field/schedule_status.html.twig');
    }
    if ($pageName === Crud::PAGE_DETAIL) {
      yield TextareaField::new('lastMessage', 'field.schedule_last_message');
      yield AssociationField::new('lastGroupSnapshot', 'field.group_snapshot');
      yield TextField::new('owner.userIdentifier', 'field.owner');
      yield DateTimeField::new('createdAt', 'field.created_at');
    }
  }
}
