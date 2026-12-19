<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Doctrine\EncryptedTextType;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Kernel;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * The secrets of a source are sealed in the database and clear everywhere the application uses them:
 * the entity, the edit form, and a save that changes nothing keeps them sealed.
 */
final class SourceSecretsCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';
  private const COLUMNS = ['headers', 'cookies', 'query', 'body', 'options'];

  public function sourceSecretsAreSealedInTheDatabase(FunctionalTester $I): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $connection = $manager->getConnection();
    $marker = 'source-secrets-'.bin2hex(random_bytes(6));

    $user = new User("$marker@example.test");
    $user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $group = (new SourceGroup())->setName($marker);
    $group->setOwner($user);
    $clear = [
      'headers' => json_encode(['Authorization' => "Bearer $marker-header"]),
      'cookies' => json_encode(['session' => "$marker-cookie"]),
      'query' => json_encode(['api_key' => "$marker-query"]),
      'body' => "{\"password\":\"$marker-body\"}",
      'options' => json_encode(['auth_bearer' => "$marker-option"]),
    ];
    $source = (new Source())->setLabel($marker)->setUrl('https://api.example.test/data')
      ->setHeaders($clear['headers'])->setCookies($clear['cookies'])->setQuery($clear['query'])
      ->setBody($clear['body'])->setOptions($clear['options']);
    $group->addSource($source);
    $manager->persist($user);
    $manager->persist($group);
    $manager->persist($source);
    $manager->flush();
    $sourceId = $source->getId();

    try {
      $this->assertSealed($connection, $sourceId, $marker);

      // Read back through Doctrine, the values are clear again.
      $manager->clear();
      $loaded = $manager->find(Source::class, $sourceId);
      Assert::assertSame($clear, [
        'headers' => $loaded->getHeaders(), 'cookies' => $loaded->getCookies(), 'query' => $loaded->getQuery(),
        'body' => $loaded->getBody(), 'options' => $loaded->getOptions(),
      ]);
      // Loading them does not write them again: a sealed value changes at each write.
      $before = $connection->fetchAssociative('SELECT headers, body FROM source WHERE id = ?', [$sourceId]);
      $manager->flush();
      Assert::assertSame($before, $connection->fetchAssociative('SELECT headers, body FROM source WHERE id = ?', [$sourceId]));

      // The edit form shows them clear, and saving it keeps them sealed and unchanged.
      $client = new HttpBrowser(HttpClient::create());
      $client->request('GET', self::BASE_URL.'/login');
      $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);
      $edit = $client->request('GET', self::BASE_URL.'/admin/source/'.$sourceId.'/edit');
      Assert::assertSame(200, $client->getResponse()->getStatusCode());
      Assert::assertSame("Bearer $marker-header", $edit->filter('input[name$="[value]"][name^="Source[headerEntries]"]')->attr('value'));
      foreach (['cookies', 'query', 'body', 'options'] as $field) {
        Assert::assertSame($clear[$field], $edit->filter(sprintf('textarea[name="Source[%s]"]', $field))->text(), $field);
      }
      $client->submitForm('Sauvegarder les modifications');
      Assert::assertLessThan(400, $client->getResponse()->getStatusCode());
      $this->assertSealed($connection, $sourceId, $marker);
      $manager->clear();
      $saved = $manager->find(Source::class, $sourceId);
      Assert::assertSame("Bearer $marker-header", json_decode($saved->getHeaders(), true)['Authorization']);
      Assert::assertSame($clear['body'], $saved->getBody());
    } finally {
      $connection->delete('source', ['id' => $sourceId]);
      $connection->delete('source_group', ['id' => $group->getId()]);
      $connection->delete('app_user', ['id' => $user->getId()]);
      $kernel->shutdown();
    }
  }

  private function assertSealed(\Doctrine\DBAL\Connection $connection, int $sourceId, string $marker): void
  {
    $row = $connection->fetchAssociative(sprintf('SELECT %s FROM source WHERE id = ?', implode(', ', self::COLUMNS)), [$sourceId]);
    foreach (self::COLUMNS as $column) {
      Assert::assertStringStartsWith(EncryptedTextType::PREFIX, $row[$column], $column);
      Assert::assertStringNotContainsString($marker, $row[$column], $column);
    }
  }
}
