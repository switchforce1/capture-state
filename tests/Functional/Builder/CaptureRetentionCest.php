<?php

declare(strict_types=1);

namespace Tests\Functional\Builder;

use App\Entity\CaptureSchedule;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Kernel;
use App\Retention\CaptureRetention;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Dotenv\Dotenv;
use Tests\Support\FunctionalTester;

/**
 * The purge, on the database: what is past the retention of its collection goes, what is still used stays.
 */
final class CaptureRetentionCest
{
  public function collectionsChooseTheirRetention(FunctionalTester $I): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $connection = $manager->getConnection();
    $marker = 'retention-form-'.bin2hex(random_bytes(6));
    $user = new User("$marker@example.test");
    $user->setPassword(password_hash('capture-state-test-password', PASSWORD_BCRYPT, ['cost' => 4]));
    $group = (new SourceGroup())->setName($marker);
    $group->setOwner($user);
    $manager->persist($user);
    $manager->persist($group);
    $manager->flush();

    try {
      $client = new HttpBrowser(HttpClient::create());
      $client->request('GET', 'http://nginx/login');
      $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => 'capture-state-test-password']);
      $detail = $client->request('GET', 'http://nginx/admin/source-group/'.$group->getId());
      Assert::assertStringContainsString('Illimitée', $detail->text());

      $client->request('GET', 'http://nginx/admin/source-group/'.$group->getId().'/edit');
      $client->submitForm('Sauvegarder les modifications', ['SourceGroup[retentionDays]' => '0']);
      Assert::assertSame(422, $client->getResponse()->getStatusCode());
      $client->submitForm('Sauvegarder les modifications', ['SourceGroup[retentionDays]' => '30']);
      Assert::assertLessThan(400, $client->getResponse()->getStatusCode());
      Assert::assertSame(30, (int) $connection->fetchOne('SELECT retention_days FROM source_group WHERE id = ?', [$group->getId()]));
      Assert::assertStringContainsString('30 jours', $client->request('GET', 'http://nginx/admin/source-group/'.$group->getId())->text());
    } finally {
      $connection->delete('source_group', ['id' => $group->getId()]);
      $connection->delete('app_user', ['id' => $user->getId()]);
      $kernel->shutdown();
    }
  }

  public function purgesExpiredCapturesButKeepsWhatIsUsed(FunctionalTester $I): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    /** @var EntityManagerInterface $manager */
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $connection = $manager->getConnection();
    $marker = 'retention-'.bin2hex(random_bytes(6));
    $now = new \DateTimeImmutable('2026-12-19 12:00:00');
    $old = $now->modify('-40 days');
    $recent = $now->modify('-2 days');

    $user = new User("$marker@example.test");
    $user->setPassword('unused');
    $group = (new SourceGroup())->setName($marker)->setRetentionDays(30);
    $group->setOwner($user);
    $kept = (new SourceGroup())->setName("$marker-forever");
    $kept->setOwner($user);
    $source = (new Source())->setLabel($marker)->setUrl('https://api.example.test/a');
    $alone = (new Source())->setLabel("$marker-alone")->setUrl('https://api.example.test/b');
    $forever = (new Source())->setLabel("$marker-forever")->setUrl('https://api.example.test/c');
    $group->addSource($source);
    $group->addSource($alone);
    $kept->addSource($forever);
    $comparedGroup = (new SourceGroupSnapshot())->setName("$marker-compared");
    $plainGroup = (new SourceGroupSnapshot())->setName("$marker-plain");
    $group->addSourceGroupSnapshot($comparedGroup);
    $group->addSourceGroupSnapshot($plainGroup);
    foreach ([$user, $group, $kept, $source, $alone, $forever, $comparedGroup, $plainGroup] as $entity) {
      $manager->persist($entity);
    }

    $capture = function (Source $source, \DateTimeImmutable $at, ?SourceGroupSnapshot $groupSnapshot = null) use ($manager): Snapshot {
      $snapshot = (new Snapshot())->setSource($source)->setRawData('{"at":"'.$at->format('c').'"}')->setCreatedAt($at);
      $groupSnapshot?->addSnapshot($snapshot);
      $manager->persist($snapshot);
      $manager->flush();

      return $snapshot;
    };
    $compared = $capture($source, $old);
    $plain = $capture($source, $old);
    $sharedOwner = $capture($source, $old);
    $sharedToo = $capture($source, $old)->sharePayloadOf($sharedOwner);
    $reference = $capture($source, $old);
    $inComparedGroup = $capture($source, $old, $comparedGroup);
    $inPlainGroup = $capture($source, $old, $plainGroup);
    $holdsRecent = $capture($source, $old);
    $recentShare = $capture($source, $recent)->sharePayloadOf($holdsRecent);
    $latest = $capture($source, $recent);
    $onlyCapture = $capture($alone, $old);
    $neverExpires = $capture($forever, $old);
    $manager->persist((new Comparison())->setReason($marker)->setSource($source)->setSnapshot1($compared)->setSnapshot2($latest));
    $manager->persist((new SourceGroupComparison())->setReason($marker)->setSourceGroupSnapshot1($comparedGroup)->setSourceGroupSnapshot2($comparedGroup));
    $schedule = (new CaptureSchedule())->setName($marker)->setOwner($user)->setCronExpression('@daily')->setTimezone('UTC')
      ->setTargetType(CaptureSchedule::TARGET_SOURCE)->setSource($source)
      ->setComparisonMode(CaptureSchedule::COMPARE_REFERENCE)->setReferenceSnapshot($reference);
    $manager->persist($schedule);
    $manager->flush();
    $ids = static fn (Snapshot ...$snapshots): array => array_map(static fn (Snapshot $snapshot): int => $snapshot->getId(), $snapshots);
    $sourceIds = [$source->getId(), $alone->getId(), $forever->getId()];
    $remaining = static fn (): array => array_map('intval', $connection->fetchFirstColumn(
      'SELECT id FROM snapshot WHERE source_id IN (?) ORDER BY id',
      [$sourceIds],
      [ArrayParameterType::INTEGER],
    ));

    try {
      $retention = new CaptureRetention($connection);
      $gone = $ids($plain, $sharedOwner, $sharedToo, $inPlainGroup);
      // Other collections of the database may have a retention too: only ours is checked here.
      Assert::assertGreaterThanOrEqual(count($gone), $retention->purge($now, true)->captures);
      Assert::assertCount(12, $remaining(), 'a dry run deletes nothing');

      $result = $retention->purge($now);

      Assert::assertGreaterThanOrEqual(count($gone), $result->captures);
      // The content shared by two expired captures goes with both.
      Assert::assertNotContains($sharedOwner->getId(), $remaining());
      Assert::assertSame($ids($compared, $reference, $inComparedGroup, $holdsRecent, $recentShare, $latest, $onlyCapture, $neverExpires), $remaining());
      // The collection capture left empty goes, the compared one stays.
      Assert::assertFalse($connection->fetchOne('SELECT 1 FROM source_group_snapshot WHERE id = ?', [$plainGroup->getId()]));
      Assert::assertSame(1, (int) $connection->fetchOne('SELECT 1 FROM source_group_snapshot WHERE id = ?', [$comparedGroup->getId()]));
      // The capture sharing a kept content still reads it.
      $manager->clear();
      Assert::assertSame('{"at":"'.$old->format('c').'"}', $manager->find(Snapshot::class, $recentShare->getId())->getRawData());
      Assert::assertSame(0, $retention->purge($now)->captures, 'nothing left to purge');
    } finally {
      $connection->executeStatement('DELETE FROM capture_schedule WHERE name = ?', [$marker]);
      $connection->executeStatement('DELETE FROM source_group_comparison WHERE reason = ?', [$marker]);
      $connection->executeStatement('DELETE FROM comparison WHERE reason = ?', [$marker]);
      $connection->executeStatement('UPDATE snapshot SET payload_snapshot_id = NULL WHERE source_id IN (?)', [$sourceIds], [ArrayParameterType::INTEGER]);
      $connection->executeStatement('DELETE FROM snapshot WHERE source_id IN (?)', [$sourceIds], [ArrayParameterType::INTEGER]);
      $connection->executeStatement('DELETE FROM source_group_snapshot WHERE name LIKE ?', ["$marker%"]);
      $connection->executeStatement('DELETE FROM source WHERE id IN (?)', [$sourceIds], [ArrayParameterType::INTEGER]);
      $connection->executeStatement('DELETE FROM source_group WHERE name LIKE ?', ["$marker%"]);
      $connection->delete('app_user', ['email' => "$marker@example.test"]);
      $kernel->shutdown();
    }
  }
}
