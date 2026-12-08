<?php

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

#[AdminRoute('/documentation/guide', name: 'documentation_guide')]
class DocumentationController extends AbstractController
{
  public function __invoke(): Response
  {
    return $this->render('admin/documentation/guide.html.twig');
  }
}
