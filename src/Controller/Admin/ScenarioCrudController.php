<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Scenario;
use App\Entity\ScenarioStep;
use App\Entity\User;
use App\Form\ScenarioStepType;
use App\Journey\LaunchOutcome;
use App\Repository\ScenarioRunRepository;
use App\Scenario\ScenarioExecutor;
use App\Scenario\ScenarioLauncher;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * Scenarios (« scénarios »): journeys and captures run in order. A scenario is
 * reached through the capture_access filter (its collection and the source of
 * each step), its runs only through it. **Run the scenario** queues a run for
 * the worker, whose steps the detail page shows as they end
 * (assets/js/admin/scenario.js).
 */
class ScenarioCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;
  use EditorActions;

  public function __construct(private readonly ScenarioRunRepository $runs)
  {
  }

  public static function getEntityFqcn(): string
  {
    return Scenario::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('scenario.entity.singular')
      ->setEntityLabelInPlural('scenario.entity.plural')
      ->setPageTitle(Crud::PAGE_DETAIL, static fn (Scenario $scenario): string => (string) $scenario->getName())
      ->setDefaultSort(['updatedAt' => 'DESC'])
      ->setSearchFields(['name', 'sourceGroup.name'])
      ->setFormThemes(['form/scenario.html.twig', '@EasyAdmin/crud/form_theme.html.twig'])
      // Renders "Run the scenario" as a POST form with its CSRF token in the row menu.
      ->overrideTemplate('crud/index', 'admin/source/index.html.twig');
  }

  public function createEntity(string $entityFqcn): Scenario
  {
    /** @var User $user */
    $user = $this->getUser();

    // A first step to fill in.
    return new Scenario()->setOwner($user)->addStep(new ScenarioStep());
  }

  public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    if ($entityInstance instanceof Scenario) {
      $entityInstance->normalize();
    }
    parent::persistEntity($entityManager, $entityInstance);
  }

  public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    if ($entityInstance instanceof Scenario) {
      // touch(): a change of the steps alone does not update the scenario's row.
      $entityInstance->normalize()->touch();
    }
    parent::updateEntity($entityManager, $entityInstance);
  }

  public function configureActions(Actions $actions): Actions
  {
    $run = Action::new('runScenario', 'scenario.action.run')
      ->setIcon('fa fa-play')
      ->setTemplatePath('admin/security/capture_action.html.twig')
      ->linkToCrudAction('runScenario');
    $schedule = Action::new('scheduleScenario', 'scenario.action.schedule')
      ->setIcon('fa fa-clock')
      ->linkToRoute('admin_capture_schedule_new', static fn (Scenario $scenario): array => ['scenario' => $scenario->getUuid()]);
    $schedules = Action::new('scenarioSchedules', 'scenario.action.schedules')
      ->setIcon('fa fa-list')
      ->linkToRoute('admin_capture_schedule_index', static fn (Scenario $scenario): array => RelatedListLink::filter('scenario', $scenario->getUuid()));

    return $this->forEditorsOnly(parent::configureActions($actions)
      ->add(Crud::PAGE_INDEX, $run)
      ->add(Crud::PAGE_INDEX, $schedule)
      ->add(Crud::PAGE_DETAIL, $run)
      ->add(Crud::PAGE_DETAIL, $schedule)
      ->add(Crud::PAGE_DETAIL, $schedules)
      ->add(Crud::PAGE_INDEX, $this->permissionsAction('scenario'))
      ->add(Crud::PAGE_DETAIL, $this->permissionsAction('scenario')), ['runScenario', 'scheduleScenario']);
  }

  /** The detail page also shows the latest runs, see crud/detail.html.twig. */
  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL) {
      $scenario = $responseParameters->get('entity')->getInstance();
      $responseParameters->set('scenario_runs', $this->runs->latest($scenario, ScenarioExecutor::HISTORY));
      $responseParameters->set('scenario_runs_limit', ScenarioExecutor::HISTORY);
    }

    return $this->addInlineFilters($responseParameters);
  }

  public function configureFilters(Filters $filters): Filters
  {
    return $filters
      ->add(TextFilter::new('name', 'field.name'))
      ->add(EntityFilter::new('sourceGroup', 'field.source_group'));
  }

  public function configureFields(string $pageName): iterable
  {
    yield TextField::new('name', 'field.name')
      ->setFormTypeOption('attr.placeholder', 'scenario.field.name_placeholder')
      ->setColumns(6);
    yield AssociationField::new('sourceGroup', 'field.source_group')
      ->setHelp('scenario.field.source_group_help')
      ->setColumns(6);
    yield $this->permissionsField()->hideOnForm();
    yield ChoiceField::new('onFailure', 'scenario.field.on_failure')
      ->setChoices([
        'scenario.on_failure.stop' => Scenario::ON_FAILURE_STOP,
        'scenario.on_failure.continue' => Scenario::ON_FAILURE_CONTINUE,
      ])
      ->renderExpanded()
      ->renderAsBadges([Scenario::ON_FAILURE_STOP => 'secondary', Scenario::ON_FAILURE_CONTINUE => 'info'])
      ->setRequired(true)
      ->setHelp('scenario.field.on_failure_help')
      ->setColumns(12);
    yield BooleanField::new('sharedSession', 'scenario.field.shared_session')
      ->renderAsSwitch(false)
      ->setTemplatePath('admin/field/scenario_session.html.twig')
      // The warning shows while the box is ticked, see scenario.js.
      ->setFormTypeOption('row_attr', ['class' => 'cs-scenario-shared', 'data-cs-scenario-shared' => ''])
      ->setHelp('scenario.field.shared_session_help')
      ->setColumns(12);
    if ($pageName === Crud::PAGE_NEW || $pageName === Crud::PAGE_EDIT) {
      yield CollectionField::new('steps', 'scenario.field.steps')
        ->setEntryType(ScenarioStepType::class)
        ->allowAdd()
        ->allowDelete()
        ->setRequired(true)
        ->setHelp($this->trans('scenario.field.steps_help', ['max' => Scenario::MAX_STEPS]))
        ->setFormTypeOptions(['by_reference' => false, 'error_bubbling' => false])
        ->setColumns(12);
    } else {
      // Field, not TextField: the steps are a list, rendered by the template.
      yield Field::new('steps', 'scenario.field.steps')
        ->setTemplatePath('admin/field/scenario_steps.html.twig');
    }
    if ($pageName === Crud::PAGE_DETAIL) {
      yield TextField::new('owner.userIdentifier', 'field.owner');
      yield DateTimeField::new('createdAt', 'field.created_at');
    }
    yield DateTimeField::new('updatedAt', 'field.updated_at')->hideOnForm();
  }

  /** Queues a run of the scenario; the detail page then shows its steps as they end. */
  #[AdminRoute('/{id}/run', name: 'run', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function runScenario(AdminContext $adminContext, ScenarioLauncher $launcher): Response
  {
    // Loaded through the capture_access filter: only the accessible scenarios.
    $id = $adminContext->getRequest()->attributes->get('id');
    $scenario = $this->container->get('doctrine')->getRepository(Scenario::class)->findOneBy(['uuid' => $id]);
    if (!$scenario instanceof Scenario) {
      throw $this->createNotFoundException();
    }
    /** @var User $user */
    $user = $this->getUser();

    [$outcome, $run] = $launcher->launch($scenario, $user, $adminContext->getRequest()->getLocale());
    match ($outcome) {
      LaunchOutcome::Queued => $this->flash('success', 'scenario.flash.queued', ['name' => (string) $scenario->getName()]),
      LaunchOutcome::AlreadyActive => $this->flash('warning', 'scenario.flash.already_active', ['name' => (string) $scenario->getName()]),
      LaunchOutcome::LimitReached => $this->flash('warning', 'scenario.flash.limit_reached'),
    };

    return $this->redirect(
      $this->generateUrl('admin_scenario_detail', ['entityId' => $scenario->getUuid()]).($run === null ? '#scenario-runs' : '#run-'.$run->getUuid()),
      Response::HTTP_SEE_OTHER,
    );
  }
}
