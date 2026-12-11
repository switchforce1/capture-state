<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Legal notice, terms of use, personal data and cookies, for every visitor. */
final class LegalController extends AbstractController
{
  /** Change it with the texts of the legal section of the functional catalogs. */
  public const string UPDATED_AT = '2026-12-11';

  /** @param array<string, string> $operator who publishes and hosts this instance, from LEGAL_* variables */
  public function __construct(
    #[Autowire([
      'publisher' => '%env(LEGAL_PUBLISHER_NAME)%',
      'address' => '%env(LEGAL_PUBLISHER_ADDRESS)%',
      'email' => '%env(LEGAL_CONTACT_EMAIL)%',
      'director' => '%env(LEGAL_PUBLICATION_MANAGER)%',
      'host' => '%env(LEGAL_HOST_NAME)%',
      'host_address' => '%env(LEGAL_HOST_ADDRESS)%',
    ])]
    private readonly array $operator,
  ) {
  }

  #[Route(path: '/legal', name: 'legal', methods: ['GET'])]
  public function index(): Response
  {
    $operator = array_map(static fn (?string $value): string => trim((string) $value), $this->operator);
    if ($operator['director'] === '') {
      $operator['director'] = $operator['publisher'];
    }

    return $this->render('default/legal.html.twig', [
      'operator' => $operator,
      'updated_at' => new \DateTimeImmutable(self::UPDATED_AT),
    ]);
  }
}
