<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Source;
use App\Entity\SourceType;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Identifier\Uuids;
use App\Journey\JourneyRunner;
use App\Journey\JourneyScriptConverter;
use App\Journey\JourneyTester;
use App\Journey\JourneyLauncher;
use App\Journey\LaunchOutcome;
use App\Repository\AiConnectorRepository;
use App\Repository\WebJourneyRunRepository;
use App\Repository\WebJourneyScreenshotRepository;
use App\Translation\TranslatesMessages;
use App\Translation\UserMessageException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * The journeys of the "web page" sources (« parcours »). A journey is reached
 * through the capture_access filter, so only those of accessible sources; its
 * runs and their screenshots only through it. **Test the journey** queues a run
 * for the worker, whose steps the detail page shows as they come
 * (assets/js/admin/journey.js); a test that waits or runs can be stopped.
 */
class WebJourneyCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  public function __construct(
    private readonly WebJourneyRunRepository $runs,
    private readonly AiConnectorRepository $connectors,
  ) {
  }

  public static function getEntityFqcn(): string
  {
    return WebJourney::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('journey.entity.singular')
      ->setEntityLabelInPlural('journey.entity.plural')
      ->setPageTitle(Crud::PAGE_DETAIL, static fn (WebJourney $journey): string => (string) $journey->getName())
      ->setDefaultSort(['updatedAt' => 'DESC'])
      ->setSearchFields(['name', 'source.label', 'source.url'])
      // Renders "Test the journey" as a POST form with its CSRF token in the row menu.
      ->overrideTemplate('crud/index', 'admin/source/index.html.twig');
  }

  public function createEntity(string $entityFqcn): WebJourney
  {
    /** @var User $user */
    $user = $this->getUser();
    $journey = new WebJourney()->setOwner($user);
    // From the source's page: its UUID, read through the capture_access filter.
    $source = $this->container->get('doctrine')->getRepository(Source::class)->find($this->getContext()?->getRequest()->query->getString('source') ?? '');
    if ($source instanceof Source && $source->getType() === SourceType::WEB_PAGE) {
      $journey->setSource($source);
    }

    return $journey;
  }

  public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    if ($entityInstance instanceof WebJourney) {
      $entityInstance->normalize();
    }
    parent::persistEntity($entityManager, $entityInstance);
  }

  public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    if ($entityInstance instanceof WebJourney) {
      $entityInstance->normalize()->touch();
    }
    parent::updateEntity($entityManager, $entityInstance);
  }

  public function configureActions(Actions $actions): Actions
  {
    $run = Action::new('runJourney', 'journey.action.run')
      ->setIcon('fa fa-play')
      ->setTemplatePath('admin/security/capture_action.html.twig')
      ->linkToCrudAction('runJourney');
    // Tests on a frequency are schedules, whose wizard opens on this journey.
    $schedule = Action::new('scheduleJourney', 'journey.action.schedule')
      ->setIcon('fa fa-clock')
      ->linkToRoute('admin_capture_schedule_new', static fn (WebJourney $journey): array => ['journey' => $journey->getUuid()]);
    $schedules = Action::new('journeySchedules', 'journey.action.schedules')
      ->setIcon('fa fa-list')
      ->linkToRoute('admin_capture_schedule_index', static fn (WebJourney $journey): array => RelatedListLink::filter('webJourney', $journey->getUuid()));

    return parent::configureActions($actions)
      ->add(Crud::PAGE_INDEX, $run)
      ->add(Crud::PAGE_INDEX, $schedule)
      ->add(Crud::PAGE_DETAIL, $run)
      ->add(Crud::PAGE_DETAIL, $schedule)
      ->add(Crud::PAGE_DETAIL, $schedules);
  }

  /** The detail page also shows the latest tests, see crud/detail.html.twig. */
  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL) {
      $journey = $responseParameters->get('entity')->getInstance();
      $responseParameters->set('journey_runs', $this->runs->latest($journey, JourneyTester::HISTORY));
      $responseParameters->set('journey_runs_limit', JourneyTester::HISTORY);
    }

    return $this->addInlineFilters($responseParameters);
  }

  public function configureFilters(Filters $filters): Filters
  {
    return $filters
      ->add(TextFilter::new('name', 'field.name'))
      ->add(EntityFilter::new('source', 'field.source'))
      ->add(ChoiceFilter::new('mode', 'journey.field.mode')->setChoices($this->modes()));
  }

  public function configureFields(string $pageName): iterable
  {
    yield TextField::new('name', 'field.name')
      ->setFormTypeOption('attr.placeholder', 'journey.field.name_placeholder')
      ->setColumns(6);
    yield AssociationField::new('source', 'field.source')
      // Only the "web page" sources; the capture_access filter keeps the accessible ones.
      ->setQueryBuilder(static fn (QueryBuilder $query): QueryBuilder => $query
        ->andWhere($query->getRootAliases()[0].'.typeCode = :webPage')
        ->setParameter('webPage', SourceType::WEB_PAGE->value)
        ->orderBy($query->getRootAliases()[0].'.label', 'ASC'))
      ->setHelp('journey.field.source_help')
      ->setColumns(6);
    yield ChoiceField::new('mode', 'journey.field.mode')
      ->setChoices($this->modes())
      ->renderExpanded()
      ->renderAsBadges([WebJourney::MODE_SCRIPT => 'secondary', WebJourney::MODE_AI => 'info'])
      ->setFormTypeOption('attr', ['data-cs-journey-mode' => ''])
      ->setColumns(12);
    yield TextareaField::new('script', 'journey.field.script')
      ->hideOnIndex()
      ->setTemplatePath('admin/field/journey_script.html.twig')
      ->setNumOfRows(14)
      ->addCssClass('cs-journey-script')
      ->setFormTypeOption('attr', [
        'spellcheck' => 'false',
        'data-cs-journey-script' => '',
        'data-placeholder-script' => $this->trans('journey.field.script_placeholder'),
        'data-placeholder-ai' => $this->trans('journey.field.description_placeholder'),
      ])
      ->setHelp('journey.field.script_help')
      ->setColumns(12);
    if ($pageName === Crud::PAGE_NEW || $pageName === Crud::PAGE_EDIT) {
      yield from $this->connectorField();
      // In JavaScript: the AI of the connector above repairs an action whose element is no longer found.
      yield BooleanField::new('selfHeal', 'journey.field.self_heal')
        ->setFormTypeOption('row_attr', ['data-cs-journey-script-only' => ''])
        ->setFormTypeOption('attr', ['data-cs-journey-self-heal' => ''])
        ->setHelp($this->trans('journey.field.self_heal_help', ['count' => JourneyRunner::MAX_HEALS]))
        ->setColumns(12);
    }
    if ($pageName === Crud::PAGE_DETAIL) {
      $journey = $this->getContext()?->getEntity()->getInstance();
      if ($journey instanceof WebJourney && !$journey->isAi()) {
        yield BooleanField::new('selfHeal', 'journey.field.self_heal')->renderAsSwitch(false);
      }
    }
    if ($pageName !== Crud::PAGE_INDEX) {
      yield from $this->visualFields($pageName);
    }
    if ($pageName === Crud::PAGE_DETAIL) {
      $journey = $this->getContext()?->getEntity()->getInstance();
      if ($journey instanceof WebJourney && ($journey->isAi() || $journey->isSelfHeal())) {
        // Virtual, with its value: the id is an integer, which a TextField refuses; the connector's name is shown instead.
        yield TextField::new('aiConnectorName', 'journey.field.connector')
          ->setVirtual(true)
          ->setValue($this->connectorName($journey));
      }
      yield TextField::new('owner.userIdentifier', 'field.owner');
      yield DateTimeField::new('createdAt', 'field.created_at');
    }
    yield DateTimeField::new('updatedAt', 'field.updated_at')->hideOnForm();
  }

  /** Queues a test of the journey; the detail page then shows its steps as they come. */
  #[AdminRoute('/{id}/run', name: 'run', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function runJourney(AdminContext $adminContext, JourneyLauncher $launcher): Response
  {
    $journey = $this->journey($adminContext);
    /** @var User $user */
    $user = $this->getUser();

    [$outcome, $run] = $launcher->launch($journey, $user, $adminContext->getRequest()->getLocale());
    match ($outcome) {
      LaunchOutcome::Queued => $this->flash('success', 'journey.flash.queued', ['name' => (string) $journey->getName()]),
      LaunchOutcome::AlreadyActive => $this->flash('warning', 'journey.flash.already_active', ['name' => (string) $journey->getName()]),
      LaunchOutcome::LimitReached => $this->flash('warning', 'journey.flash.limit_reached'),
    };

    return $this->redirect(
      $this->generateUrl('admin_web_journey_detail', ['entityId' => $journey->getUuid()]).($run === null ? '#journey-runs' : '#run-'.$run->getUuid()),
      Response::HTTP_SEE_OTHER,
    );
  }

  /**
   * Stops a test that waits or runs, by whoever may see the journey: a waiting test at once, a running
   * one at the worker's next check, which closes the browser (JourneyRunner::run()). What the journey
   * already did on the site stays done.
   */
  #[AdminRoute('/{id}/runs/{runId}/stop', name: 'stop', options: ['methods' => ['POST'], 'requirements' => ['runId' => Uuids::PATTERN]])]
  #[IsCsrfTokenValid('journey_stop')]
  public function stopRun(AdminContext $adminContext, ClockInterface $clock, string $runId): Response
  {
    $journey = $this->journey($adminContext);
    // The run only through its journey, which the capture_access filter let through.
    $run = $this->runs->findOfJourney($journey, $runId) ?? throw $this->createNotFoundException();

    if ($this->runs->requestStop($run, $clock->now())) {
      $this->flash('success', 'journey.flash.stop_requested', ['name' => (string) $journey->getName()]);
    } else {
      $this->flash('info', 'journey.flash.already_finished', ['name' => (string) $journey->getName()]);
    }

    return $this->redirect(
      $this->generateUrl('admin_web_journey_detail', ['entityId' => $journey->getUuid()]).'#run-'.$run->getUuid(),
      Response::HTTP_SEE_OTHER,
    );
  }

  #[AdminRoute('/{id}/runs/{runId}/steps/{step}/screenshot', name: 'screenshot', options: ['methods' => ['GET'], 'requirements' => ['runId' => Uuids::PATTERN, 'step' => '\d+']])]
  public function screenshot(AdminContext $adminContext, WebJourneyScreenshotRepository $screenshots, string $runId, int $step): Response
  {
    $journey = $this->journey($adminContext);
    // The run only through its journey, which the capture_access filter let through.
    $run = $this->runs->findOfJourney($journey, $runId) ?? throw $this->createNotFoundException();
    $image = $screenshots->find((int) $run->getId(), $step) ?? throw $this->createNotFoundException();

    $response = new Response($image, Response::HTTP_OK, [
      'Content-Type' => 'image/jpeg',
      'X-Content-Type-Options' => 'nosniff',
      'Content-Security-Policy' => "default-src 'none'",
    ]);

    // A step's screenshot never changes.
    return $response->setPrivate()->setMaxAge(3600);
  }

  /** The highlight of the pixels of a step that changed since the compared test, see VisualCheck. */
  #[AdminRoute('/{id}/runs/{runId}/steps/{step}/diff', name: 'screenshot_diff', options: ['methods' => ['GET'], 'requirements' => ['runId' => Uuids::PATTERN, 'step' => '\d+']])]
  public function screenshotDiff(AdminContext $adminContext, WebJourneyScreenshotRepository $screenshots, string $runId, int $step): Response
  {
    $journey = $this->journey($adminContext);
    $run = $this->runs->findOfJourney($journey, $runId) ?? throw $this->createNotFoundException();
    $image = $screenshots->findDiff((int) $run->getId(), $step) ?? throw $this->createNotFoundException();

    $response = new Response($image, Response::HTTP_OK, [
      'Content-Type' => 'image/jpeg',
      'X-Content-Type-Options' => 'nosniff',
      'Content-Security-Policy' => "default-src 'none'",
    ]);

    // Computed once, when the test ended.
    return $response->setPrivate()->setMaxAge(3600);
  }

  /**
   * Makes a finished test with screenshots the one the next tests are compared with,
   * or goes back to the latest passed test when it already is: accepting a visual change.
   */
  #[AdminRoute('/{id}/runs/{runId}/reference', name: 'reference', options: ['methods' => ['POST'], 'requirements' => ['runId' => Uuids::PATTERN]])]
  #[IsCsrfTokenValid('journey_reference')]
  public function setReference(AdminContext $adminContext, EntityManagerInterface $entityManager, string $runId): Response
  {
    $journey = $this->journey($adminContext);
    $run = $this->runs->findOfJourney($journey, $runId) ?? throw $this->createNotFoundException();

    if ($journey->getReferenceRun() === $run) {
      $journey->setReferenceRun(null);
      $this->flash('success', 'journey.visual.flash.reference_cleared');
    } elseif ($run->isActive() || !$run->hasScreenshots()) {
      $this->flash('warning', 'journey.visual.flash.reference_unusable');
    } else {
      $journey->setReferenceRun($run);
      $this->flash('success', 'journey.visual.flash.reference_set');
    }
    $entityManager->flush();

    return $this->redirect(
      $this->generateUrl('admin_web_journey_detail', ['entityId' => $journey->getUuid()]).'#run-'.$run->getUuid(),
      Response::HTTP_SEE_OTHER,
    );
  }

  /**
   * The code a passed test in plain language becomes, see JourneyScriptConverter: shown before the
   * journey changes, with the choice of self-repair.
   */
  #[AdminRoute('/{id}/runs/{runId}/convert', name: 'convert', options: ['methods' => ['GET'], 'requirements' => ['runId' => Uuids::PATTERN]])]
  public function convertRun(AdminContext $adminContext, JourneyScriptConverter $converter, string $runId): Response
  {
    $journey = $this->journey($adminContext);
    $run = $this->runs->findOfJourney($journey, $runId) ?? throw $this->createNotFoundException();
    try {
      $script = $converter->convert($run, $adminContext->getRequest()->getLocale());
    } catch (UserMessageException $exception) {
      $this->addFlash('warning', $this->errorMessage($exception));

      return $this->redirect($this->generateUrl('admin_web_journey_detail', ['entityId' => $journey->getUuid()]).'#run-'.$run->getUuid(), Response::HTTP_SEE_OTHER);
    }

    return $this->render('admin/journey/convert.html.twig', [
      'journey' => $journey,
      'run' => $run,
      'script' => $script,
      'max_heals' => JourneyRunner::MAX_HEALS,
    ]);
  }

  /**
   * Replaces the description by the code of the test, computed again here: never code posted by the
   * browser. The description stays as the journey's goal, for the AI that repairs.
   */
  #[AdminRoute('/{id}/runs/{runId}/convert', name: 'convert_apply', options: ['methods' => ['POST'], 'requirements' => ['runId' => Uuids::PATTERN]])]
  #[IsCsrfTokenValid('journey_convert')]
  public function applyConversion(AdminContext $adminContext, JourneyScriptConverter $converter, EntityManagerInterface $entityManager, string $runId): Response
  {
    $journey = $this->journey($adminContext);
    $run = $this->runs->findOfJourney($journey, $runId) ?? throw $this->createNotFoundException();
    $detail = $this->generateUrl('admin_web_journey_detail', ['entityId' => $journey->getUuid()]);
    if (!$journey->isAi()) {
      $this->flash('info', 'journey.convert.flash.already_script', ['name' => (string) $journey->getName()]);

      return $this->redirect($detail, Response::HTTP_SEE_OTHER);
    }
    try {
      $script = $converter->convert($run, $adminContext->getRequest()->getLocale());
    } catch (UserMessageException $exception) {
      $this->addFlash('warning', $this->errorMessage($exception));

      return $this->redirect($detail.'#run-'.$run->getUuid(), Response::HTTP_SEE_OTHER);
    }
    $selfHeal = $adminContext->getRequest()->request->getBoolean('self_heal');
    $journey->setGoal($journey->getScript())
      ->setScript($script)
      ->setMode(WebJourney::MODE_SCRIPT)
      ->setSelfHeal($selfHeal && $journey->getAiConnectorId() !== null)
      ->normalize()
      ->touch();
    $entityManager->flush();
    $this->flash('success', $journey->isSelfHeal() ? 'journey.convert.flash.converted_self_heal' : 'journey.convert.flash.converted', ['name' => (string) $journey->getName()]);

    return $this->redirect($detail, Response::HTTP_SEE_OTHER);
  }

  /** Loaded through the capture_access filter: only the journeys of accessible sources. */
  private function journey(AdminContext $adminContext): WebJourney
  {
    $id = $adminContext->getRequest()->attributes->get('id') ?? $adminContext->getRequest()->query->get('entityId');
    $journey = $id === null ? null : $this->container->get('doctrine')->getRepository(WebJourney::class)->find($id);

    return $journey instanceof WebJourney ? $journey : throw $this->createNotFoundException();
  }

  /** Visual regression, see VisualCheck: whether and how the screenshots are compared, and the threshold. */
  private function visualFields(string $pageName): iterable
  {
    if ($pageName !== Crud::PAGE_DETAIL) {
      yield FormField::addFieldset('journey.visual.title')
        ->setIcon('fa fa-images')
        ->setHelp('journey.visual.help');
    }
    yield ChoiceField::new('visualCheck', 'journey.visual.field.check')
      ->setChoices([
        'journey.visual.check.off' => WebJourney::VISUAL_OFF,
        'journey.visual.check.report' => WebJourney::VISUAL_REPORT,
        'journey.visual.check.fail' => WebJourney::VISUAL_FAIL,
      ])
      ->renderExpanded()
      ->setColumns(12);
    yield NumberField::new('visualThreshold', 'journey.visual.field.threshold')
      ->setNumDecimals(2)
      ->setFormTypeOptions(['html5' => true, 'attr' => ['min' => 0, 'max' => 100, 'step' => 0.01]])
      ->setHelp('journey.visual.field.threshold_help')
      ->setColumns(4);
  }

  /** @return array<string, string> */
  private function modes(): array
  {
    return [
      'journey.mode.script' => WebJourney::MODE_SCRIPT,
      'journey.mode.ai' => WebJourney::MODE_AI,
    ];
  }

  /** The journey's owner, whose connectors the AI tests use. */
  private function owner(): ?User
  {
    $journey = $this->getContext()?->getEntity()->getInstance();
    $owner = $journey instanceof WebJourney && $journey->getOwner() !== null ? $journey->getOwner() : $this->getUser();

    return $owner instanceof User ? $owner : null;
  }

  private function connectorField(): iterable
  {
    $journey = $this->getContext()?->getEntity()->getInstance();
    $owner = $this->owner();
    $connectors = $uuids = [];
    foreach ($owner !== null ? $this->connectors->listFor($owner, true) : [] as $id => $connector) {
      $connectors[sprintf('%s · %s', $connector['name'], $connector['model'])] = (int) $id;
      $uuids[(int) $id] = $connector['uuid'];
    }
    // A connector disabled since it was chosen stays visible, so that saving does not drop it silently.
    if ($journey instanceof WebJourney && $journey->getAiConnectorId() !== null && !in_array($journey->getAiConnectorId(), $connectors, true)) {
      $connectors[$this->trans('journey.connector_disabled')] = $journey->getAiConnectorId();
      $uuids[$journey->getAiConnectorId()] = $this->connectors->listFor($owner)[$journey->getAiConnectorId()]['uuid'] ?? '';
    }

    yield ChoiceField::new('aiConnectorId', 'journey.field.connector')
      ->setChoices($connectors)
      ->setFormTypeOptions([
        'choice_value' => static fn (?int $id): string => $uuids[$id] ?? '',
        'placeholder' => $connectors === [] ? 'journey.connector_none' : 'journey.connector_placeholder',
        'row_attr' => ['data-cs-journey-ai' => ''],
      ])
      ->setHelp($this->trans('journey.field.connector_help', ['url' => $this->generateUrl('admin_ai_settings_index')]))
      ->setColumns(6);
  }

  private function connectorName(WebJourney $journey): string
  {
    $owner = $journey->getOwner();
    $connector = $owner === null ? null : ($this->connectors->listFor($owner)[$journey->getAiConnectorId()] ?? null);
    if ($connector === null) {
      return $this->trans('journey.connector_deleted');
    }
    $name = sprintf('%s · %s', $connector['name'], $connector['model']);

    return (int) $connector['enabled'] === 1 ? $name : $this->trans('journey.connector_disabled_named', ['name' => $name]);
  }
}
