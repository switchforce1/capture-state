<?php

namespace App\Controller\Admin;

use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\Tag;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Response;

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

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('MDM - Snapshot data', 'fa fa-dashboard');

        // CAPTURES
        yield MenuItem::section('Captures');
        yield MenuItem::linkTo(SourceGroup::class, 'SourceGroups', 'fa fa-archive')
            ->setAction('index');
        yield MenuItem::linkTo(Source::class, 'Sources', 'fa fa-dot-circle')->setAction('index');
        yield MenuItem::linkTo(Snapshot::class, 'Snapshots', 'fa fa-camera')->setAction('index');
        yield MenuItem::linkTo(Comparison::class, 'Comparisons', 'fa fa-binoculars')->setAction('index');

        // GROUPS
        yield MenuItem::section('Groups');
        yield MenuItem::linkTo(SourceGroupSnapshot::class, 'SourceGroupSnapshots', 'fa fa-layer-group')
            ->setAction('index');
        yield MenuItem::linkTo(SourceGroupComparison::class, 'SourceGroupComparisons', 'fa fa-list-check')->setAction('index');

        // TAGS
        yield MenuItem::section('Tags');
        yield MenuItem::linkTo(Tag::class, 'Tags', 'fas fa-tag')->setAction('index');
    }

    public function configureActions(): Actions
    {
        return parent::configureActions()
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }


}
