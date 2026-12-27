<?php

declare(strict_types=1);

namespace App\Command;

use App\Audit\AuditLog;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** The only way to make an application administrator: no page changes it. */
#[AsCommand(name: 'app:user:administrator', description: 'Donner ou retirer à un compte l’administration de l’application')]
final class UserAdministratorCommand extends Command
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly AuditLog $audit,
  ) {
    parent::__construct();
  }

  protected function configure(): void
  {
    $this
      ->addArgument('email', InputArgument::REQUIRED)
      ->addOption('revoke', null, InputOption::VALUE_NONE, 'Retirer l’administration au lieu de la donner');
  }

  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => User::normalizeEmail($input->getArgument('email'))]);
    if ($user === null) {
      $io->error('Aucun compte pour cette adresse.');
      return self::FAILURE;
    }

    $administrator = !$input->getOption('revoke');
    if ($user->isAdministrator() !== $administrator) {
      $user->setAdministrator($administrator);
      $this->entityManager->flush();
      $this->audit->record($administrator ? AuditLog::ADMINISTRATOR_GRANTED : AuditLog::ADMINISTRATOR_REVOKED, 'user', $user->getId(), $user->getUserIdentifier());
    }
    $io->success($administrator
      ? 'Ce compte administre l’application. S’il est connecté, il doit se reconnecter.'
      : 'Ce compte n’administre pas l’application.');

    return self::SUCCESS;
  }
}
