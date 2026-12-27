<?php

declare(strict_types=1);

namespace App\Fixtures;

use App\Builder\ComparisonBuilder;
use App\Builder\SnapshotDeduplicator;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\User;
use App\Formatter\SourceContentNormalizer;
use Doctrine\ORM\EntityManagerInterface;
use Fidry\AliceDataFixtures\ProcessorInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Completes the entities of fixtures/data before they are saved, with the services of the application:
 * the password hash, what a capture derives from its response, and the comparisons.
 *
 * Development and test only, like the fixtures: see when@dev and when@test in config/services.yaml.
 */
final class DemoProcessor implements ProcessorInterface
{
  private const string RESPONSES = __DIR__.'/responses/';

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly UserPasswordHasherInterface $passwordHasher,
    private readonly SourceContentNormalizer $normalizer,
    private readonly ComparisonBuilder $comparisonBuilder,
  ) {
  }

  public function preProcess(string $id, object $object): void
  {
    match (true) {
      $object instanceof User => $this->account($object),
      $object instanceof Snapshot => $this->capture($object),
      // Its captures come before it in the fixtures, so they are complete.
      $object instanceof Comparison => $this->comparisonBuilder->refreshComparisonData($object),
      default => null,
    };
  }

  public function postProcess(string $id, object $object): void
  {
  }

  /** Everything is saved in one go at the end: stopping here changes nothing. */
  private function account(User $user): void
  {
    $email = $user->getUserIdentifier();
    if ($this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]) !== null) {
      throw new \LogicException(sprintf('Le compte %s existe déjà : rien n’a été modifié.', $email));
    }
    $user->setPassword($this->passwordHasher->hashPassword($user, $user->getPassword()));
  }

  private function capture(Snapshot $snapshot): void
  {
    $type = $snapshot->getSource()->getType();
    if ($snapshot->getPayloadSnapshot() === null) {
      $file = self::RESPONSES.$snapshot->getRawData();
      if (!is_file($file)) {
        throw new \LogicException(sprintf('Réponse introuvable : %s', $file));
      }
      $response = (string) file_get_contents($file);
      $snapshot->setRawData($response)->setData($this->normalizer->toData($type, $response));
    }
    $response = (string) $snapshot->getRawData();
    $snapshot->setContentHash(SnapshotDeduplicator::hash($type, $response))->setSize(strlen($response));
  }
}
