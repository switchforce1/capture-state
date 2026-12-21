<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Ai\AiProvider;
use App\Entity\User;
use App\Repository\AiUsageRepository;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The tokens the user's AI calls used, by month and connector over the last months, then for the
 * chosen month by feature and by schedule (see App\Ai\AiUsage). Only the user's own calls.
 */
#[AdminRoute('/settings/ai-usage', name: 'ai_usage')]
final class AiUsageController extends AbstractController
{
  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(Request $request, #[CurrentUser] User $user, AiUsageRepository $usage): Response
  {
    $rows = $usage->monthly((int) $user->getId());
    $months = [];
    foreach ($rows as $row) {
      $months[$row['month']]['rows'][] = $row + ['label' => AiProvider::tryFrom($row['provider'])?->label() ?? $row['provider']];
      $months[$row['month']]['calls'] = ($months[$row['month']]['calls'] ?? 0) + $row['calls'];
      $months[$row['month']]['tokens'] = ($months[$row['month']]['tokens'] ?? 0) + $row['input'] + $row['output'];
    }
    $current = (new \DateTimeImmutable())->format('Y-m');
    $month = $request->query->getString('month');
    if (!isset($months[$month])) {
      $month = array_key_first($months) ?? $current;
    }

    return $this->render('admin/ai/usage.html.twig', [
      'months' => $months,
      'month' => $month,
      'details' => $usage->details((int) $user->getId(), $month),
      'history' => AiUsageRepository::MONTHS,
    ]);
  }
}
