<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:user:create', description: 'Créer un compte Capture State')]
final class CreateUserCommand extends Command
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly UserPasswordHasherInterface $passwordHasher,
  ) {
    parent::__construct();
  }

  protected function configure(): void
  {
    $this->addArgument('email', InputArgument::REQUIRED);
  }

  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $email = User::normalizeEmail($input->getArgument('email'));
    if (strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $io->error('Adresse e-mail invalide.');
      return self::INVALID;
    }

    if ($this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]) !== null) {
      $io->error('Un compte existe déjà pour cette adresse.');
      return self::FAILURE;
    }

    $password = $io->askHidden('Mot de passe (12 caractères minimum)');
    if ($password === null || strlen($password) < 12) {
      $io->error('Le mot de passe doit contenir au moins 12 caractères.');
      return self::INVALID;
    }

    $user = new User($email);
    $user->setPassword($this->passwordHasher->hashPassword($user, $password));
    $this->entityManager->persist($user);
    $this->entityManager->flush();
    $io->success('Compte créé.');

    return self::SUCCESS;
  }
}
