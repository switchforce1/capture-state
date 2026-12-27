<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLog;
use App\Entity\User;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * The audit log: the entries of the organizations the user administers (owner or admin role),
 * and their own changes, newest first, by organization.
 */
#[AdminRoute('/settings/audit', name: 'audit')]
final class AuditController extends AbstractController
{
  public function __construct(private readonly AuditLog $audit)
  {
  }

  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(Request $request, #[CurrentUser] User $user): Response
  {
    $organizations = $this->audit->administeredBy($user);
    // "All organizations" sends an empty value, which getInt() refuses with a 400.
    $organization = (int) $request->query->getString('organization') ?: null;
    if ($organization !== null && !isset($organizations[$organization])) {
      $organization = null;
    }
    $page = max(1, (int) $request->query->getString('page', '1'));
    ['entries' => $entries, 'total' => $total] = $this->audit->readableBy($user, $organization, $page);

    return $this->render('admin/audit/index.html.twig', [
      'entries' => $entries,
      'total' => $total,
      'page' => $page,
      'pages' => max(1, (int) ceil($total / AuditLog::PER_PAGE)),
      'organizations' => $organizations,
      'organization' => $organization,
    ])->setPrivate()->setMaxAge(0);
  }
}
