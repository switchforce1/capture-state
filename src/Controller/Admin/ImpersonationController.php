<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Component\Routing\Attribute\Route;

/** Where the forms to sign in as another user, and to come back, are posted. */
final class ImpersonationController
{
  /** Handled by the firewall (switch_user in security.yaml), like the logout. */
  #[Route('/admin/impersonation', name: 'admin_impersonation', methods: ['POST'])]
  public function switch(): never
  {
    throw new \LogicException('The firewall answers before this controller.');
  }
}
