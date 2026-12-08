<?php

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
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

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    public function index(): Response
    {
        return $this->render('admin/dashboard/index.html.twig', [
            'dashboard_controller_filepath' => (new \ReflectionClass(static::class))->getFileName(),
        ]);
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Snapshot Dashboard');
    }

    public function configureUserMenu(UserInterface $user): UserMenu
    {
        return parent::configureUserMenu($user)->addMenuItems([
            MenuItem::linkToRoute('Connecteurs IA', 'fa fa-robot', 'admin_ai_settings_index'),
        ]);
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('MDM - Snapshot data', 'fa fa-dashboard');

        // CAPTURES
        yield MenuItem::section('Captures');
        yield MenuItem::linkTo(SourceGroupCrudController::class, 'Collections de sources', 'fa fa-archive')
            ->setAction('index');
        yield MenuItem::linkTo(SourceCrudController::class, 'Sources', 'fa fa-dot-circle')->setAction('index');
        yield MenuItem::linkTo(SnapshotCrudController::class, 'Snapshots', 'fa fa-camera')->setAction('index');
        yield MenuItem::linkTo(ComparisonCrudController::class, 'Comparisons', 'fa fa-binoculars')->setAction('index');

        // GROUPS
        yield MenuItem::section('Groups');
        yield MenuItem::linkTo(SourceGroupSnapshotCrudController::class, 'Captures de collections', 'fa fa-layer-group')
            ->setAction('index');
        yield MenuItem::linkTo(SourceGroupComparisonCrudController::class, 'Comparaisons de collections', 'fa fa-list-check')->setAction('index');

        // TAGS
        yield MenuItem::section('Tags');
        yield MenuItem::linkTo(TagCrudController::class, 'Tags', 'fas fa-tag')->setAction('index');

        yield MenuItem::section('Sécurité');
        yield MenuItem::linkToRoute('Organisations', 'fa fa-users', 'admin_organizations_index');

        yield MenuItem::section('Documentation');
        yield MenuItem::linkToRoute('Guide d’utilisation', 'fa fa-book', 'admin_documentation_guide');
    }

    public function configureActions(): Actions
    {
        return parent::configureActions()
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }


}
