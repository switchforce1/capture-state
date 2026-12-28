<?php

namespace App\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\UserMenu;
use Symfony\Component\Security\Core\User\UserInterface;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Response;

use App\Controller\Admin\ComparisonCrudController;
use App\Controller\Admin\SnapshotCrudController;
use App\Controller\Admin\SourceCrudController;
use App\Controller\Admin\ScenarioCrudController;
use App\Controller\Admin\WebJourneyCrudController;
use App\Controller\Admin\SourceGroupCrudController;
use App\Controller\Admin\SourceGroupComparisonCrudController;
use App\Controller\Admin\SourceGroupSnapshotCrudController;
use App\Controller\Admin\TagCrudController;
use App\Entity\Comparison;
use App\Entity\Organization;
use App\Builder\AvailabilityBuilder;
use App\Builder\DashboardStatsBuilder;
use App\Translation\Locales;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Workspace\Workspace;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DashboardStatsBuilder $statsBuilder,
        private readonly AvailabilityBuilder $availabilityBuilder,
        private readonly Workspace $workspace,
    ) {
    }

    public function index(): Response
    {
        // Of the current organization and environment.
        $query = fn (string $class): QueryBuilder => $this->workspace->restrict($this->entityManager->createQueryBuilder()->from($class, 'e'));
        $count = static fn (string $class): int => (int) $query($class)->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
        $latest = static fn (string $class): array => $query($class)->select('e')->orderBy('e.createdAt', 'DESC')->setMaxResults(5)->getQuery()->getResult();

        return $this->render('admin/dashboard/index.html.twig', [
            'counts' => [
                'groups' => $count(SourceGroup::class),
                'sources' => $count(Source::class),
                'snapshots' => $count(Snapshot::class),
                'comparisons' => $count(Comparison::class),
                'groupSnapshots' => $count(SourceGroupSnapshot::class),
                'groupComparisons' => $count(SourceGroupComparison::class),
            ],
            'recentSnapshots' => $latest(Snapshot::class),
            'recentComparisons' => $latest(Comparison::class),
            'stats' => $this->statsBuilder->build(),
            'availability' => $this->availabilityBuilder->build(),
        ]);
    }

    public function configureDashboard(): Dashboard
    {
        // Shows the language switcher in the settings menu (gear icon); the
        // ?_locale= choice it links to is handled by App\EventSubscriber\LocaleSubscriber.
        return Dashboard::new()
            ->setTitle('cheqGaps')
            ->setLocales(Locales::NAMES);
    }

    public function configureCrud(): Crud
    {
        // Dates follow the interface language, without seconds, like the custom pages
        // (|format_datetime('medium', 'short') and App\Formatter\DateTimeFormatter).
        return parent::configureCrud()
            ->setDefaultRowAction(Action::DETAIL)
            ->setDateFormat('medium')
            ->setDateTimeFormat('medium', 'short');
    }

    public function configureAssets(): Assets
    {
        // Applies the theme chosen in the settings menu before the first paint
        // (see assets/js/admin/theme.js),
        // taking over the one saved under the application's former name.
        return parent::configureAssets()
            ->addHtmlContentToHead('<script>try{var t=localStorage.getItem("cheqgaps/theme"),f=localStorage.getItem("capture-state/theme");if(f){if(!t){t=f;localStorage.setItem("cheqgaps/theme",f)}localStorage.removeItem("capture-state/theme")}if(t==="ocean"||t==="dusk"||t==="blue"){document.documentElement.dataset.csTheme=t}}catch(e){}</script>')
            ->addWebpackEncoreEntry('admin');
    }

    public function configureUserMenu(UserInterface $user): UserMenu
    {
        // Without EasyAdmin's links to log out and to leave an impersonation: both only take POST, and are forms
        // in admin/layout/_user_menu.html.twig and _impersonation.html.twig.
        return parent::configureUserMenu($user)->setMenuItems([
            MenuItem::linkToRoute('notification.title', 'fa fa-bell', 'admin_notifications_index'),
            MenuItem::linkToRoute('channel.title', 'fa fa-paper-plane', 'admin_notification_channels_index'),
            MenuItem::linkToRoute('api_token.title', 'fa fa-key', 'admin_api_tokens_index'),
            MenuItem::linkToRoute('two_factor.title', 'fa fa-shield-halved', 'admin_two_factor_index'),
            MenuItem::linkToRoute('menu.ai_connectors', 'fa fa-robot', 'admin_ai_settings_index'),
            // Opens the cookie dialog, see public/js/cookie-consent.js.
            MenuItem::linkToUrl('consent.manage', 'fa fa-cookie-bite', '#')->setCssClass('cs-cookie-settings'),
        ]);
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('menu.home', 'fa fa-house');

        // The order follows the workflow: configure, capture, compare, then automate.
        // Each section is a group the sidebar folds, see templates/admin/layout/_main_menu.html.twig.
        yield MenuItem::section('menu.configuration');
        yield MenuItem::linkTo(SourceGroupCrudController::class, 'entity.source_group.plural', 'fa fa-archive')
            ->setAction('index');
        yield MenuItem::linkTo(EnvironmentCrudController::class, 'environment.entity.plural', 'fa fa-server')->setAction('index');
        yield MenuItem::linkTo(SourceCrudController::class, 'entity.source.plural', 'fa fa-dot-circle')->setAction('index');
        yield MenuItem::linkTo(WebJourneyCrudController::class, 'journey.entity.plural', 'fa fa-route')->setAction('index');
        yield MenuItem::linkTo(TagCrudController::class, 'entity.tag.plural', 'fas fa-tag')->setAction('index');

        yield MenuItem::section('menu.captures');
        yield MenuItem::linkTo(SnapshotCrudController::class, 'entity.snapshot.plural', 'fa fa-camera')->setAction('index');
        yield MenuItem::linkTo(SourceGroupSnapshotCrudController::class, 'entity.group_snapshot.plural', 'fa fa-layer-group')
            ->setAction('index');

        yield MenuItem::section('menu.comparisons');
        yield MenuItem::linkTo(ComparisonCrudController::class, 'entity.comparison.plural', 'fa fa-binoculars')->setAction('index');
        yield MenuItem::linkTo(SourceGroupComparisonCrudController::class, 'entity.group_comparison.plural', 'fa fa-list-check')
            ->setAction('index');

        // Scenarios chain journeys and captures; schedules run captures, journeys and scenarios.
        yield MenuItem::section('menu.automation');
        yield MenuItem::linkTo(ScenarioCrudController::class, 'scenario.entity.plural', 'fa fa-diagram-project')->setAction('index');
        yield MenuItem::linkTo(CaptureScheduleCrudController::class, 'entity.capture_schedule.plural', 'fa fa-clock')
            ->setAction('index');

        yield MenuItem::section('menu.settings');
        yield MenuItem::linkTo(UserCrudController::class, 'entity.user.plural', 'fa fa-user')->setAction('index')->setPermission(User::ROLE_ADMINISTRATOR);
        yield MenuItem::linkTo(OrganizationCrudController::class, 'entity.organization.plural', 'fa fa-users')->setAction('index');
        // Also for the members of an organization, see UrlRuleCrudController.
        $user = $this->getUser();
        if ($user instanceof User && ($user->isAdministrator() || $this->entityManager->getRepository(Organization::class)->participatedBy($user) !== [])) {
            yield MenuItem::linkTo(UrlRuleCrudController::class, 'url_rule.title', 'fa fa-ban')->setAction('index');
        }
        yield MenuItem::linkToRoute('menu.ai_connectors', 'fa fa-robot', 'admin_ai_settings_index');
        yield MenuItem::linkToRoute('ai_usage.title', 'fa fa-gauge-high', 'admin_ai_usage_index');
        yield MenuItem::linkToRoute('api_token.title', 'fa fa-key', 'admin_api_tokens_index');
        yield MenuItem::linkToRoute('two_factor.title', 'fa fa-shield-halved', 'admin_two_factor_index');
        yield MenuItem::linkToRoute('audit.title', 'fa fa-clipboard-list', 'admin_audit_index');
        yield MenuItem::linkToRoute('channel.title', 'fa fa-paper-plane', 'admin_notification_channels_index');

        yield MenuItem::section('menu.help');
        yield MenuItem::linkToRoute('menu.guide', 'fa fa-book', 'admin_documentation_guide');
        yield MenuItem::linkToRoute('menu.public_site', 'fa fa-arrow-up-right-from-square', 'index');
        yield MenuItem::linkToRoute('legal.link', 'fa fa-scale-balanced', 'legal');
    }

    public function configureActions(): Actions
    {
        // On detail, edit and new pages, the index action is rendered as a
        // chevron link above the title (templates/admin/crud/_back_link.html.twig).
        return parent::configureActions()
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_EDIT, Action::INDEX)
            ->add(Crud::PAGE_NEW, Action::INDEX);
    }


}
