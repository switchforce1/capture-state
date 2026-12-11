<?php

namespace App\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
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
use App\Controller\Admin\SourceGroupCrudController;
use App\Controller\Admin\SourceGroupComparisonCrudController;
use App\Controller\Admin\SourceGroupSnapshotCrudController;
use App\Controller\Admin\TagCrudController;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function index(): Response
    {
        $doctrine = $this->entityManager;
        $count = static fn (string $class): int => $doctrine->getRepository($class)->count([]);

        return $this->render('admin/dashboard/index.html.twig', [
            'counts' => [
                'groups' => $count(SourceGroup::class),
                'sources' => $count(Source::class),
                'snapshots' => $count(Snapshot::class),
                'comparisons' => $count(Comparison::class),
                'groupSnapshots' => $count(SourceGroupSnapshot::class),
                'groupComparisons' => $count(SourceGroupComparison::class),
            ],
            'recentSnapshots' => $doctrine->getRepository(Snapshot::class)->findBy([], ['createdAt' => 'DESC'], 5),
            'recentComparisons' => $doctrine->getRepository(Comparison::class)->findBy([], ['createdAt' => 'DESC'], 5),
        ]);
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Capture State');
    }

    public function configureCrud(): Crud
    {
        return parent::configureCrud()
            ->setDefaultRowAction(Action::DETAIL);
    }

    public function configureAssets(): Assets
    {
        // Applies the theme chosen in the settings menu before the first paint
        // (see assets/js/admin/theme.js).
        return parent::configureAssets()
            ->addHtmlContentToHead('<script>try{var t=localStorage.getItem("capture-state/theme");if(t==="ocean"||t==="dusk"||t==="blue"){document.documentElement.dataset.csTheme=t}}catch(e){}</script>')
            ->addWebpackEncoreEntry('admin');
    }

    public function configureUserMenu(UserInterface $user): UserMenu
    {
        return parent::configureUserMenu($user)->addMenuItems([
            MenuItem::linkToRoute('Connecteurs IA', 'fa fa-robot', 'admin_ai_settings_index'),
        ]);
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Accueil', 'fa fa-house');

        // The order follows the workflow: configure, capture, then compare.
        yield MenuItem::section('Configuration');
        yield MenuItem::linkTo(SourceGroupCrudController::class, 'Collections de sources', 'fa fa-archive')
            ->setAction('index');
        yield MenuItem::linkTo(SourceCrudController::class, 'Sources', 'fa fa-dot-circle')->setAction('index');
        yield MenuItem::linkTo(TagCrudController::class, 'Tags', 'fas fa-tag')->setAction('index');

        yield MenuItem::section('Captures');
        yield MenuItem::linkTo(SnapshotCrudController::class, 'Captures de sources', 'fa fa-camera')->setAction('index');
        yield MenuItem::linkTo(SourceGroupSnapshotCrudController::class, 'Captures de collections', 'fa fa-layer-group')
            ->setAction('index');

        yield MenuItem::section('Comparaisons');
        yield MenuItem::linkTo(ComparisonCrudController::class, 'Comparaisons de sources', 'fa fa-binoculars')->setAction('index');
        yield MenuItem::linkTo(SourceGroupComparisonCrudController::class, 'Comparaisons de collections', 'fa fa-list-check')
            ->setAction('index');

        yield MenuItem::section('Paramètres');
        yield MenuItem::linkTo(OrganizationCrudController::class, 'Organisations', 'fa fa-users')->setAction('index');
        yield MenuItem::linkToRoute('Connecteurs IA', 'fa fa-robot', 'admin_ai_settings_index');

        yield MenuItem::section('Aide');
        yield MenuItem::linkToRoute('Guide d’utilisation', 'fa fa-book', 'admin_documentation_guide');
        yield MenuItem::linkToRoute('Site public', 'fa fa-arrow-up-right-from-square', 'index');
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
