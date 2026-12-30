<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Ai\AiProvider;
use App\Ai\AiSchedulePlanner;
use App\Ai\AiUsage;
use App\Ai\ConnectorVault;
use App\Builder\CronExpressionBuilder;
use App\Builder\ReferenceCaptureLister;
use App\Repository\AiConnectorRepository;
use App\Entity\CaptureSchedule;
use Doctrine\ORM\QueryBuilder;
use App\Entity\Environment;
use App\Entity\Scenario;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Factory\PlannedScheduleFactory;
use App\Form\CheckRuleType;
use App\Form\CronFrequencyType;
use App\Form\ReferenceCaptureType;
use App\Formatter\CronFormatter;
use App\Formatter\DateTimeFormatter;
use App\Identifier\Uuids;
use App\Repository\AiUsageRepository;
use App\Repository\CaptureScheduleRunRepository;
use App\Repository\NotificationChannelRepository;
use App\Scheduler\CaptureScheduleLauncher;
use App\Scheduler\LaunchOutcome;
use App\Translation\TranslatesMessages;
use App\Translation\UserMessageException;
use App\Workspace\Workspace;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TimezoneField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class CaptureScheduleCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;
  use EditorActions;

  private const HISTORY_LIMIT = 20;

  /** Session keys of the AI's drafts (one per ?plan= token) and of the request being written. */
  private const string PLAN = 'schedule_plan_';
  private const string PLAN_DRAFT = 'schedule_plan_request';

  public function __construct(
    private readonly CaptureScheduleRunRepository $runs,
    private readonly CronFormatter $cronFormatter,
    private readonly AiConnectorRepository $connectors,
    private readonly NotificationChannelRepository $channels,
    private readonly PlannedScheduleFactory $plannedSchedules,
    private readonly AiUsageRepository $usage,
    private readonly Workspace $workspace,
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
      ->setFormThemes(['form/schedule.html.twig', 'form/reference_capture.html.twig', '@EasyAdmin/crud/form_theme.html.twig'])
      // Renders "Run now" as a POST form with its CSRF token in the row menu.
      ->overrideTemplate('crud/index', 'admin/source/index.html.twig')
      ->overrideTemplate('crud/new', 'admin/schedule/new.html.twig')
      ->overrideTemplate('crud/edit', 'admin/schedule/edit.html.twig');
  }

  public function createEntity(string $entityFqcn): CaptureSchedule
  {
    /** @var User $user */
    $user = $this->getUser();
    $schedule = new CaptureSchedule()->setOwner($user);
    $named = fn (string $parameter): string => $this->getContext()?->getRequest()->query->getString($parameter) ?? '';
    // From a journey's page: its UUID, read through the capture_access filter.
    $journey = $this->container->get('doctrine')->getRepository(WebJourney::class)->find($named('journey'));
    if ($journey instanceof WebJourney) {
      $schedule->setTargetType(CaptureSchedule::TARGET_JOURNEY)->setWebJourney($journey)->setComparisonMode(CaptureSchedule::COMPARE_NONE);
    }
    // Prepared by the AI from a request in plain language, see planWithAi(): nothing is saved before the wizard.
    $plan = $this->plan();
    if ($plan !== null) {
      $this->plannedSchedules->apply($schedule, $plan, $user);
    }
    // From a capture's suggested verifications: its source, likewise.
    $source = $this->container->get('doctrine')->getRepository(Source::class)->find($named('source'));
    if ($source instanceof Source) {
      $schedule->setTargetType(CaptureSchedule::TARGET_SOURCE)->setSource($source);
    }
    // From a scenario's page, likewise.
    $scenario = $this->container->get('doctrine')->getRepository(Scenario::class)->find($named('scenario'));
    if ($scenario instanceof Scenario) {
      $schedule->setTargetType(CaptureSchedule::TARGET_SCENARIO)->setScenario($scenario)->setComparisonMode(CaptureSchedule::COMPARE_NONE);
    }
    // In the current environment at first, unless the AI's draft decided.
    if ($plan === null && !$this->workspace->isElsewhere()) {
      $schedule->setEnvironment($this->workspace->environment());
    }

    return $schedule;
  }

  public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    if ($entityInstance instanceof CaptureSchedule) {
      $entityInstance->normalize()->planNextRun()->setAiLocale($this->getContext()->getRequest()->getLocale());
    }
    parent::persistEntity($entityManager, $entityInstance);
    // The AI's draft has served: the wizard saved what the user validated.
    $token = $this->getContext()?->getRequest()->query->getString('plan') ?? '';
    if ($token !== '') {
      $this->getContext()->getRequest()->getSession()->remove(self::PLAN.$token);
    }
  }

  public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
  {
    // The expression, the time zone or the switch may have changed.
    if ($entityInstance instanceof CaptureSchedule) {
      $entityInstance->normalize()->planNextRun()->setAiLocale($this->getContext()->getRequest()->getLocale());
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
      ->displayIf(static fn (CaptureSchedule $schedule): bool => !$schedule->isTestTarget())
      ->linkToUrl(fn (CaptureSchedule $schedule): string => match (true) {
        $schedule->isSourceTarget() => $this->generateUrl('admin_snapshot_index', RelatedListLink::filter('source', $schedule->getSource()->getUuid())),
        $schedule->isCollectionTarget() => $this->generateUrl('admin_source_group_snapshot_index', RelatedListLink::filter('sourceGroup', $schedule->getSourceGroup()->getUuid())),
        default => '#',
      });
    // Its tests are in the journey's history, with their steps and screenshots.
    $journey = Action::new('scheduleJourney', 'journey.action.view_journey')
      ->setIcon('fa fa-route')
      ->displayIf(static fn (CaptureSchedule $schedule): bool => $schedule->isJourneyTarget())
      ->linkToUrl(fn (CaptureSchedule $schedule): string => $schedule->getWebJourney() === null
        ? '#'
        : $this->generateUrl('admin_web_journey_detail', ['entityId' => $schedule->getWebJourney()->getUuid()]).'#journey-runs');

    // Its runs are in the scenario's history, with the result of each step.
    $scenario = Action::new('scheduleScenario', 'scenario.action.view')
      ->setIcon('fa fa-diagram-project')
      ->displayIf(static fn (CaptureSchedule $schedule): bool => $schedule->isScenarioTarget())
      ->linkToUrl(fn (CaptureSchedule $schedule): string => $schedule->getScenario() === null
        ? '#'
        : $this->generateUrl('admin_scenario_detail', ['entityId' => $schedule->getScenario()->getUuid()]).'#scenario-runs');

    // A monitoring described in plain language, prepared by the AI, then reviewed in this wizard.
    $plan = Action::new('planWithAi', 'schedule_plan.action')
      ->setIcon('fa fa-wand-magic-sparkles')
      ->linkToRoute('admin_capture_schedule_plan')
      ->createAsGlobalAction();

    return $this->forEditorsOnly(parent::configureActions($actions)
      ->add(Crud::PAGE_INDEX, $plan)
      ->add(Crud::PAGE_INDEX, $runNow)
      ->add(Crud::PAGE_DETAIL, $runNow)
      ->add(Crud::PAGE_DETAIL, $captures)
      ->add(Crud::PAGE_DETAIL, $journey)
      ->add(Crud::PAGE_DETAIL, $scenario), ['runNow']);
  }

  /** The detail page also shows the latest runs, see crud/detail.html.twig. */
  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    // The wizard prepared by the AI: what it understood and what it could not use.
    if ($responseParameters->get('pageName') === Crud::PAGE_NEW && ($plan = $this->plan()) !== null) {
      $responseParameters->set('schedule_plan', $plan);
    }
    if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL) {
      $responseParameters->set('schedule_runs', $this->runs->latest($responseParameters->get('entity')->getInstance(), self::HISTORY_LIMIT));
      $responseParameters->set('schedule_runs_limit', self::HISTORY_LIMIT);
    }

    return $this->addInlineFilters($responseParameters);
  }

  /**
   * A monitoring described in plain language: the request and the connector, then, once the AI
   * prepared it (AiSchedulePlanner), the wizard filled with its draft, saved only by the user.
   * Without a matching source, the page offers to create the one it describes.
   */
  #[AdminRoute('/plan', name: 'plan', options: ['methods' => ['GET']])]
  public function planWithAi(Request $request): Response
  {
    /** @var User $user */
    $user = $this->getUser();
    $draft = $request->getSession()->get(self::PLAN_DRAFT, []);

    return $this->render('admin/schedule/plan.html.twig', [
      'connectors' => $this->connectors->listFor($user, true),
      'request_text' => is_array($draft) ? (string) ($draft['request'] ?? '') : '',
      'selected' => is_array($draft) ? (int) ($draft['connector'] ?? 0) : 0,
      'new_source' => is_array($draft) ? ($draft['new_source'] ?? null) : null,
      'explanation' => is_array($draft) ? ($draft['explanation'] ?? null) : null,
      'max_length' => AiSchedulePlanner::MAX_REQUEST_LENGTH,
    ]);
  }

  #[AdminRoute('/plan', name: 'plan_ask', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('schedule_plan')]
  public function askPlan(
    Request $request,
    AiSchedulePlanner $planner,
    ConnectorVault $vault,
    AiUsage $usage,
    Uuids $uuids,
    #[Autowire(service: 'limiter.ai_question')] RateLimiterFactoryInterface $limiter,
  ): Response {
    /** @var User $user */
    $user = $this->getUser();
    $session = $request->getSession();
    $text = mb_substr($request->request->getString('request'), 0, AiSchedulePlanner::MAX_REQUEST_LENGTH);
    $selected = $uuids->id('ai_connector', $request->request->getString('connector')) ?? 0;
    $session->set(self::PLAN_DRAFT, ['request' => $text, 'connector' => $selected]);
    try {
      $text = AiSchedulePlanner::request($text);
      // Only the user's own enabled connectors can be used; the key stays on the server.
      $item = $selected === 0 ? null : $this->connectors->activeKey($user, $selected);
      if ($item === null) {
        throw new UserMessageException('error.ai_connector_unavailable');
      }
      if (!$limiter->create('user-'.$user->getId())->consume()->isAccepted()) {
        throw new UserMessageException('error.ai_question_rate_limited');
      }
      $inventory = $planner->inventory($user);
      $plan = $usage->within((int) $user->getId(), $selected, AiUsage::FEATURE_PLANNING, null, static fn (): array => $planner->plan(
        AiProvider::from($item['provider']), $item['model'], $vault->open($item['sealed_key']),
        $text, $inventory, new CaptureSchedule()->getTimezone(), $request->getLocale(),
      ));
      if ($plan['target_type'] === null) {
        // Nothing to capture yet: the source it describes, to create first.
        $session->set(self::PLAN_DRAFT, ['request' => $text, 'connector' => $selected, 'new_source' => $plan['new_source'], 'explanation' => $plan['explanation']]);
        $this->flash('info', 'schedule_plan.flash.new_source');

        return $this->redirectToRoute('admin_capture_schedule_plan', [], Response::HTTP_SEE_OTHER);
      }
      $token = bin2hex(random_bytes(8));
      $session->set(self::PLAN.$token, $plan);
      $session->remove(self::PLAN_DRAFT);

      return $this->redirectToRoute('admin_capture_schedule_new', ['plan' => $token], Response::HTTP_SEE_OTHER);
    } catch (\DomainException|\RuntimeException $exception) {
      $this->addFlash('warning', $this->errorMessage($exception));
    }

    return $this->redirectToRoute('admin_capture_schedule_plan', [], Response::HTTP_SEE_OTHER);
  }

  /** The draft of the AI named by ?plan=, from the session of whoever asked for it. */
  private function plan(): ?array
  {
    $request = $this->getContext()?->getRequest();
    $token = $request?->query->getString('plan') ?? '';
    if (!ctype_xdigit($token) || strlen($token) !== 16) {
      return null;
    }
    $plan = $request->getSession()->get(self::PLAN.$token);

    return is_array($plan) ? $plan : null;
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

    return $this->render('admin/schedule/_frequency_preview.html.twig', [
      'runs' => $runs,
      'error' => $error,
      'timezone' => $timezone,
      'description' => $runs === [] ? null : $this->cronFormatter->describe($expression),
    ]);
  }

  /** Captures offered as a reference for a collection or a source, loaded by schedule.js. */
  #[AdminRoute('/reference/options', name: 'reference_options', options: ['methods' => ['GET']])]
  public function referenceOptions(Request $request, ReferenceCaptureLister $references): JsonResponse
  {
    $class = $request->query->getString('target') === CaptureSchedule::TARGET_SOURCE ? Source::class : SourceGroup::class;
    // A query, unlike find(), always goes through the capture_access filter.
    $target = $this->container->get('doctrine')->getRepository($class)->findOneBy(['uuid' => Uuids::valid($request->query->getString('id'))])
      ?? throw $this->createNotFoundException();

    return new JsonResponse($references->options($target));
  }

  #[AdminRoute('/{id}/run-now', name: 'run_now', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('capture_action')]
  public function runNow(AdminContext $adminContext, CaptureScheduleLauncher $launcher)
  {
    $id = $adminContext->getRequest()->attributes->get('id');
    // Loaded through the capture_access filter: only the schedules of accessible collections and sources.
    $schedule = $this->container->get('doctrine')
      ->getRepository(CaptureSchedule::class)
      ->findOneBy(['uuid' => Uuids::valid($id)]) ?? throw $this->createNotFoundException();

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
      ->add(ChoiceFilter::new('targetType', 'field.schedule_target')->setChoices(self::choices('schedule.target.', CaptureSchedule::TARGETS)))
      ->add(EntityFilter::new('sourceGroup', 'field.source_group'))
      ->add(EntityFilter::new('source', 'field.source'))
      ->add(EntityFilter::new('webJourney', 'journey.entity.singular'))
      ->add(EntityFilter::new('scenario', 'scenario.entity.singular'));
  }

  public function configureFields(string $pageName): iterable
  {
    if (!in_array($pageName, [Crud::PAGE_INDEX, Crud::PAGE_DETAIL], true)) {
      yield from $this->formFields();

      return;
    }

    yield TextField::new('name', 'field.name');
    yield TextField::new('targetType', 'field.schedule_target')
      ->setTemplatePath('admin/field/schedule_target.html.twig');
    yield TextField::new('cronExpression', 'field.schedule_cron')
      ->formatValue(fn (?string $value): string => $this->cronFormatter->describe((string) $value));
    yield TimezoneField::new('timezone', 'field.schedule_timezone')
      ->hideOnIndex();
    yield BooleanField::new('enabled', 'field.schedule_enabled');
    yield TextField::new('comparisonMode', 'field.schedule_compare')
      ->setTemplatePath('admin/field/schedule_comparison.html.twig');
    // A journey or a scenario is not captured: no verifications nor analysis to show.
    $schedule = $this->getContext()?->getEntity()->getInstance();
    if ($pageName === Crud::PAGE_DETAIL && !($schedule instanceof CaptureSchedule && $schedule->isTestTarget())) {
      // Field, not TextField: the rules are a list, rendered by the template.
      yield Field::new('checks', 'field.schedule_checks')
        ->setTemplatePath('admin/field/schedule_checks.html.twig');
      yield Field::new('aiAnalysis', 'field.schedule_ai_analysis')
        ->setTemplatePath('admin/field/schedule_ai.html.twig');
    }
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
    if ($pageName === Crud::PAGE_DETAIL) {
      yield TextareaField::new('lastMessage', 'field.schedule_last_message');
      yield TextField::new('owner.userIdentifier', 'field.owner');
      yield TextField::new('notify', 'field.schedule_notify')
        ->formatValue(fn (mixed $value): string => $this->trans('schedule.notify.'.$value));
      yield Field::new('channelIds', 'field.schedule_channels')
        ->formatValue(function (mixed $value, ?CaptureSchedule $schedule): string {
          $names = array_column(array_intersect_key($this->channelChoices($schedule?->getOwner()), array_flip($schedule?->getChannelIds() ?? [])), 'name');

          return $names === [] ? $this->trans('schedule.channels_none') : implode(', ', $names);
        });
      // Its AI calls this month against its ceiling, see App\Ai\AiUsage.
      yield IntegerField::new('aiTokenLimit', 'ai_usage.field.schedule_limit')
        ->formatValue(function (mixed $value, ?CaptureSchedule $schedule): string {
          $used = $schedule?->getId() === null ? 0 : $this->usage->scheduleTokensThisMonth($schedule->getId());

          return $this->trans($value === null ? 'ai_usage.schedule_used' : 'ai_usage.schedule_used_limit', ['used' => $used, 'limit' => (int) $value]);
        });
      yield DateTimeField::new('createdAt', 'field.created_at');
    }
  }

  /**
   * One fieldset per step. schedule.js shows them one at a time, with the
   * summary before the last one's fields (admin/schedule/_wizard.html.twig).
   */
  private function formFields(): iterable
  {
    yield FormField::addFieldset('schedule.step.target')->addCssClass('cs-wizard-step cs-wizard-step-target');
    yield TextField::new('name', 'field.name')->setColumns(12);
    yield from $this->targetFields();

    yield FormField::addFieldset('schedule.step.frequency')->addCssClass('cs-wizard-step cs-wizard-step-frequency');
    yield TextField::new('cronExpression', 'field.schedule_cron')
      ->setFormType(CronFrequencyType::class)
      ->setColumns(12);
    yield TimezoneField::new('timezone', 'field.schedule_timezone')->setColumns(12);

    yield FormField::addFieldset('schedule.step.comparison')->addCssClass('cs-wizard-step cs-wizard-step-comparison');
    yield from $this->comparisonFields();

    yield FormField::addFieldset('schedule.step.checks')->addCssClass('cs-wizard-step cs-wizard-step-checks');
    yield CollectionField::new('checks', 'field.schedule_checks')
      ->setEntryType(CheckRuleType::class)
      ->setRequired(false)
      ->allowAdd()
      ->allowDelete()
      ->setHelp('field.schedule_checks_help')
      ->setFormTypeOptions(['by_reference' => false, 'error_bubbling' => false, 'entry_options' => ['connectors' => $this->ruleConnectors(), 'connector_uuids' => array_column($this->owner() === null ? [] : $this->connectors->listFor($this->owner()), 'uuid', 'id')]])
      ->setColumns(12);

    yield FormField::addFieldset('schedule.step.ai')->addCssClass('cs-wizard-step cs-wizard-step-ai');
    yield from $this->aiFields();

    yield FormField::addFieldset('schedule.step.summary')->addCssClass('cs-wizard-step cs-wizard-step-summary');
    yield BooleanField::new('enabled', 'field.schedule_enabled')
      ->setHelp('field.schedule_enabled_help')
      ->setColumns(12);
    // The report of each run reaches the owner as a notification (bell of the header).
    yield ChoiceField::new('notify', 'field.schedule_notify')
      ->setChoices([
        'schedule.notify.always' => CaptureSchedule::NOTIFY_ALWAYS,
        'schedule.notify.problems' => CaptureSchedule::NOTIFY_PROBLEMS,
        'schedule.notify.changes' => CaptureSchedule::NOTIFY_CHANGES,
        'schedule.notify.never' => CaptureSchedule::NOTIFY_NEVER,
      ])
      ->renderExpanded()
      ->setRequired(true)
      ->setHelp('field.schedule_notify_help')
      ->setColumns(12);
    // The owner's channels, which the reports also go to; only names leave the server.
    $channels = $uuids = [];
    foreach ($this->channelChoices($this->owner()) as $id => $channel) {
      $label = sprintf('%s · %s', $channel['name'], $this->trans('channel.types.'.$channel['type']));
      $channels[(int) $channel['enabled'] === 1 ? $label : $this->trans('schedule.channel_disabled', ['name' => $label])] = $id;
      $uuids[$id] = $channel['uuid'];
    }
    yield ChoiceField::new('channelIds', 'field.schedule_channels')
      ->setChoices($channels)
      ->setFormTypeOption('choice_value', static fn (?int $id): string => $uuids[$id] ?? '')
      ->allowMultipleChoices()
      ->renderExpanded()
      ->setRequired(false)
      ->setHelp($this->trans($channels === [] ? 'field.schedule_channels_none' : 'field.schedule_channels_help', ['url' => $this->generateUrl('admin_notification_channels_index')]))
      ->setColumns(12);
    // Here rather than in the AI step, which a journey or a scenario skips although their AI calls count too.
    yield IntegerField::new('aiTokenLimit', 'ai_usage.field.schedule_limit')
      ->setRequired(false)
      ->setFormTypeOptions(['attr' => ['min' => 1000, 'step' => 1000, 'placeholder' => 'ai_usage.field.schedule_limit_placeholder']])
      ->setHelp($this->trans('ai_usage.field.schedule_limit_help', ['url' => $this->generateUrl('admin_ai_usage_index')]))
      ->setColumns(6);
  }

  /** @return array<int, array<string, mixed>> */
  private function channelChoices(?User $owner): array
  {
    return $owner?->getId() === null ? [] : $this->channels->listFor($owner->getId());
  }

  /** The schedule's owner, whose connectors the runs use. */
  private function owner(): ?User
  {
    $schedule = $this->getContext()?->getEntity()->getInstance();
    $owner = $schedule instanceof CaptureSchedule && $schedule->getOwner() !== null ? $schedule->getOwner() : $this->getUser();

    return $owner instanceof User ? $owner : null;
  }

  /**
   * The connectors an AI rule can choose, label => id: the owner's, a disabled
   * one marked so, since a rule may have chosen it before. Only names and
   * models leave the server, never keys.
   *
   * @return array<string, int>
   */
  private function ruleConnectors(): array
  {
    $owner = $this->owner();
    $connectors = [];
    foreach ($owner === null ? [] : $this->connectors->listFor($owner) as $id => $connector) {
      $label = sprintf('%s · %s', $connector['name'], $connector['model']);
      $connectors[(int) $connector['enabled'] === 1 ? $label : $this->trans('schedule.check.connector_disabled', ['name' => $label])] = (int) $id;
    }

    return $connectors;
  }

  private function aiFields(): iterable
  {
    // The connectors of the schedule's owner, since the runs use their keys.
    $schedule = $this->getContext()?->getEntity()->getInstance();
    $owner = $this->owner();
    $connectors = $uuids = [];
    foreach ($owner !== null ? $this->connectors->listFor($owner, true) : [] as $id => $connector) {
      $connectors[sprintf('%s · %s', $connector['name'], $connector['model'])] = (int) $id;
      $uuids[(int) $id] = $connector['uuid'];
    }
    // A connector disabled since it was chosen stays visible, so that saving does not drop it silently.
    if ($schedule instanceof CaptureSchedule && $schedule->getAiConnectorId() !== null && !in_array($schedule->getAiConnectorId(), $connectors, true)) {
      $connectors[$this->trans('schedule.ai_connector_disabled')] = $schedule->getAiConnectorId();
      $uuids[$schedule->getAiConnectorId()] = $this->connectors->listFor($owner)[$schedule->getAiConnectorId()]['uuid'] ?? '';
    }

    yield ChoiceField::new('aiConnectorId', 'field.schedule_ai_connector')
      ->setChoices($connectors)
      ->setFormTypeOptions([
        'choice_value' => static fn (?int $id): string => $uuids[$id] ?? '',
        'placeholder' => $connectors === [] ? 'schedule.ai_connector_none' : 'schedule.ai_connector_placeholder',
        'attr' => ['data-ai-connectors' => (string) count($connectors)],
      ])
      ->setRequired(false)
      ->setHelp($this->trans('field.schedule_ai_connector_help', ['url' => $this->generateUrl('admin_ai_settings_index')]))
      ->setColumns(12);
    yield BooleanField::new('aiAnalysis', 'field.schedule_ai_analysis')
      ->setHelp('field.schedule_ai_analysis_help')
      ->setColumns(12);
    yield ChoiceField::new('aiMode', 'field.schedule_ai_mode')
      ->setChoices(['schedule.ai_mode.diff' => CaptureSchedule::AI_DIFF, 'schedule.ai_mode.captures' => CaptureSchedule::AI_CAPTURES])
      ->renderExpanded()
      ->setRequired(true)
      ->setFormTypeOption('row_attr', ['data-ai-mode' => ''])
      ->setColumns(12);
  }

  /** The rows marked data-schedule-for are shown by schedule.js for their target and comparison. */
  private function targetFields(): iterable
  {
    yield ChoiceField::new('targetType', 'field.schedule_target')
      ->setChoices(self::choices('schedule.target.', CaptureSchedule::TARGETS))
      ->renderExpanded()
      ->setRequired(true)
      ->setHelp('field.schedule_target_help')
      ->setColumns(12);
    yield AssociationField::new('sourceGroup', 'field.source_group')
      ->setFormTypeOption('row_attr', ['data-schedule-for' => CaptureSchedule::TARGET_COLLECTION])
      ->setColumns(12);
    yield AssociationField::new('source', 'field.source')
      ->setFormTypeOption('row_attr', ['data-schedule-for' => CaptureSchedule::TARGET_SOURCE])
      ->setColumns(12);
    yield AssociationField::new('environment', 'field.schedule_environment')
      ->setQueryBuilder($this->environmentChoices(...))
      ->setFormTypeOption('row_attr', ['data-schedule-for' => 'captured'])
      ->setRequired(false)
      ->setHelp('field.schedule_environment_help')
      ->setColumns(12);
    // The journeys of the accessible sources, through the capture_access filter.
    yield AssociationField::new('webJourney', 'journey.entity.singular')
      ->setFormTypeOption('row_attr', ['data-schedule-for' => CaptureSchedule::TARGET_JOURNEY])
      ->setFormTypeOption('choice_label', static fn (WebJourney $journey): string => sprintf('%s · %s', $journey->getName(), $journey->getSource()?->getLabel()))
      ->setHelp('field.schedule_journey_help')
      ->setColumns(12);
    yield AssociationField::new('scenario', 'scenario.entity.singular')
      ->setFormTypeOption('row_attr', ['data-schedule-for' => CaptureSchedule::TARGET_SCENARIO])
      ->setHelp('field.schedule_scenario_help')
      ->setColumns(12);
  }

  /** Environments shared with the user, plus those the schedule already uses, see EnvironmentRepository::offeredTo(). */
  private function environmentChoices(QueryBuilder $queryBuilder): QueryBuilder
  {
    $schedule = $this->getContext()?->getEntity()->getInstance();

    return $this->container->get('doctrine')->getRepository(Environment::class)
      ->offeredTo($queryBuilder, $this->getUser(), ...($schedule instanceof CaptureSchedule ? [$schedule->getEnvironment(), $schedule->getComparedEnvironment()] : []));
  }

  private function comparisonFields(): iterable
  {
    yield ChoiceField::new('comparisonMode', 'field.schedule_compare')
      ->setChoices(self::choices('schedule.comparison.', [CaptureSchedule::COMPARE_NONE, CaptureSchedule::COMPARE_PREVIOUS, CaptureSchedule::COMPARE_REFERENCE, CaptureSchedule::COMPARE_SOURCE, CaptureSchedule::COMPARE_ENVIRONMENT]))
      ->renderExpanded()
      ->setRequired(true)
      ->setHelp('field.schedule_compare_help')
      ->setColumns(12);
    foreach ([
      'referenceGroupSnapshot' => [CaptureSchedule::TARGET_COLLECTION, SourceGroupSnapshot::class],
      'referenceSnapshot' => [CaptureSchedule::TARGET_SOURCE, Snapshot::class],
    ] as $property => [$target, $class]) {
      yield TextField::new($property, 'field.schedule_reference.'.$target)
        ->setFormType(ReferenceCaptureType::class)
        ->setFormTypeOptions([
          'capture_class' => $class,
          'row_attr' => [
            'data-schedule-for' => $target,
            'data-schedule-reference' => $this->generateUrl('admin_capture_schedule_reference_options', ['target' => $target]),
          ],
        ])
        ->setRequired(false)
        ->setColumns(12);
    }
    yield AssociationField::new('comparedSource', 'field.schedule_compared_source')
      ->setFormTypeOption('row_attr', ['data-schedule-for' => CaptureSchedule::TARGET_SOURCE, 'data-schedule-compared' => ''])
      ->setRequired(false)
      ->setHelp('field.schedule_compared_source_help')
      ->setColumns(12);
    yield AssociationField::new('comparedEnvironment', 'field.schedule_compared_environment')
      ->setQueryBuilder($this->environmentChoices(...))
      ->setFormTypeOption('row_attr', ['data-schedule-for' => 'captured', 'data-schedule-compared-environment' => ''])
      ->setRequired(false)
      ->setHelp('field.schedule_compared_environment_help')
      ->setColumns(12);
  }

  /**
   * @param list<string> $values
   *
   * @return array<string, string>
   */
  private static function choices(string $prefix, array $values): array
  {
    return array_combine(array_map(static fn (string $value): string => $prefix.$value, $values), $values);
  }
}
