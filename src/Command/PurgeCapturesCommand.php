<?php

declare(strict_types=1);

namespace App\Command;

use App\Retention\CaptureRetention;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** The nightly purge of the worker (App\Scheduler\Message\PurgeExpiredCaptures), on demand. */
#[AsCommand(name: 'app:captures:purge', description: 'Supprimer les captures plus anciennes que la conservation de leur collection')]
final class PurgeCapturesCommand extends Command
{
  public function __construct(
    private readonly CaptureRetention $retention,
    private readonly ClockInterface $clock,
  ) {
    parent::__construct();
  }

  protected function configure(): void
  {
    $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compter les captures à supprimer sans les supprimer');
  }

  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);
    $result = $this->retention->purge($this->clock->now(), (bool) $input->getOption('dry-run'));
    if ($result->dryRun) {
      $io->note(sprintf('%d capture(s) seraient supprimées.', $result->captures));
    } else {
      $io->success(sprintf('%d capture(s) et %d collection(s) de captures supprimées.', $result->captures, $result->collectionCaptures));
    }

    return self::SUCCESS;
  }
}
