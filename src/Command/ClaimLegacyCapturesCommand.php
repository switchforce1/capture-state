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

#[AsCommand(name: 'app:captures:claim-legacy', description: 'Attribuer les anciennes données privées sans propriétaire à un compte')]
final class ClaimLegacyCapturesCommand extends Command
{
  public function __construct(private readonly EntityManagerInterface $entityManager)
  {
    parent::__construct();
  }

  protected function configure(): void
  {
    $this->addArgument('email', InputArgument::REQUIRED);
  }

  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $owner = $this->entityManager->getRepository(User::class)
      ->findOneBy(['email' => User::normalizeEmail($input->getArgument('email'))]);
    if ($owner === null) {
      $io->error('Compte introuvable.');
      return self::FAILURE;
    }

    $connection = $this->entityManager->getConnection();
    [$groups, $tags] = $connection->transactional(static fn ($connection): array => [
      $connection->executeStatement(
        'UPDATE source_group SET owner_id = ? WHERE owner_id IS NULL AND NOT EXISTS (SELECT 1 FROM source_group_team shared WHERE shared.source_group_id = source_group.id)',
        [$owner->getId()],
      ),
      $connection->executeStatement('UPDATE tag SET owner_id = ? WHERE owner_id IS NULL', [$owner->getId()]),
    ]);
    $io->success(sprintf('%d groupe(s) de sources et %d tag(s) attribués.', $groups, $tags));

    return self::SUCCESS;
  }
}
