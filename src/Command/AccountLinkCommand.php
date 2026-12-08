<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Security\AccountLinkGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:link', description: 'Générer un lien temporaire d’inscription ou de récupération')]
final class AccountLinkCommand extends Command
{
  public function __construct(
    private readonly EntityManagerInterface $manager,
    private readonly AccountLinkGenerator $links,
  ) {
    parent::__construct();
  }

  protected function configure(): void
  {
    $this->addArgument('email', InputArgument::REQUIRED)
      ->addOption('reset', null, InputOption::VALUE_NONE, 'Réinitialiser un compte existant')
      ->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Adresse de l’application', 'http://localhost:8099');
  }

  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $email = User::normalizeEmail($input->getArgument('email'));
    if (strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $io->error('Adresse e-mail invalide.');
      return self::INVALID;
    }

    $user = $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
    $reset = $input->getOption('reset');
    if ($reset !== ($user !== null)) {
      $io->error($reset ? 'Compte introuvable.' : 'Un compte existe déjà pour cette adresse.');
      return self::FAILURE;
    }

    $output->writeln($this->links->generate($input->getOption('base-url'), $email, $user), OutputInterface::OUTPUT_RAW);

    return self::SUCCESS;
  }
}
