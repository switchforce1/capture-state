<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\User;
use App\Workspace\Workspace;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/** Changes the current organization and environment, from the selectors of the header (App\Workspace\Workspace). */
#[AdminRoute('/workspace', name: 'workspace')]
final class WorkspaceController extends AbstractController
{
  #[AdminRoute('', name: 'choose', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('workspace')]
  public function choose(Request $request, #[CurrentUser] User $user, Workspace $workspace): Response
  {
    // Empty for all of them.
    $id = static fn (string $name): ?int => (int) $request->request->getString($name) ?: null;
    $workspace->choose($user, $id('organization'), $id('environment'));

    // Back to a page of the admin only.
    $return = $request->request->getString('return');

    return $this->redirect(
      preg_match('~^/admin(?:[/?][^\\\\\x00-\x20]*)?$~D', $return) === 1 ? $return : $this->generateUrl('admin'),
      Response::HTTP_SEE_OTHER,
    );
  }
}
