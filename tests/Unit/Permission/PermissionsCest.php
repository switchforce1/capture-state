<?php

declare(strict_types=1);

namespace Tests\Unit\Permission;

use App\Entity\Comparison;
use App\Entity\Organization;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Factory\SourceFactory;
use App\Organization\CollectionAccess;
use App\Organization\OrganizationRoles;
use App\Organization\ReadOnlyException;
use App\Permission\Permissions;
use App\Permission\Scope;
use Codeception\Stub;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Tests\Support\UnitTester;

final class PermissionsCest
{
  /** An editor captures the whole collection, a source they do not edit included, but changes neither. */
  public function aCollectionCaptureHoldsSourcesTheUserDoesNotEdit(UnitTester $I): void
  {
    [$source, $editor] = $this->sharedSource();
    $source->restrictEditing(Scope::PRIVATE);
    $snapshot = (new Snapshot())->setSource($source)->setOwner($editor);
    $access = $this->access($editor);

    $access->denyUnlessCapturable($snapshot);
    $access->denyUnlessEditable((new Comparison())->setSource($source));
    foreach ([$source, $snapshot] as $refused) {
      $I->expectThrowable(new ReadOnlyException((string) $refused, ReadOnlyException::RESTRICTED), static fn () => $access->denyUnlessEditable($refused));
    }
    $source->restrictEditing(Scope::INHERIT);
    $I->assertTrue($access->canEdit($snapshot));
  }

  public function showsWhereARightComesFrom(UnitTester $I): void
  {
    [$source] = $this->sharedSource();
    $snapshot = (new Snapshot())->setSource($source);
    $I->assertSame(['scope' => 'organization', 'name' => 'Acme', 'inherited' => true, 'names' => ['Acme']], Permissions::visibility($snapshot));
    $I->assertSame(['scope' => 'organization', 'name' => 'Acme', 'inherited' => false, 'names' => ['Acme']], Permissions::visibility($source->getSourceGroup()));
    $source->restrictVisibility(Scope::PRIVATE);
    $I->assertSame(['scope' => 'private', 'name' => 'author@example.test', 'inherited' => true, 'names' => ['author@example.test']], Permissions::visibility($snapshot));
    $I->assertSame(['scope' => 'inherit', 'name' => null, 'inherited' => true, 'names' => []], Permissions::editing($snapshot));
  }

  /** Its secrets go with it. */
  public function aCopyIsAsRestrictedAsItsSource(UnitTester $I): void
  {
    [$source] = $this->sharedSource();
    $source->restrictVisibility(Scope::PRIVATE)->restrictEditing(Scope::PRIVATE);
    $copy = (new SourceFactory())->duplicate($source);
    $I->assertSame(['private', 'private'], [$copy->getVisibility(), $copy->getEditing()]);
  }

  /** @return array{Source, User} a source shared with an organization, and one of its editors */
  private function sharedSource(): array
  {
    $author = new User('author@example.test');
    $group = (new SourceGroup())->setName('Shop')->shareWith(new Organization('Acme', $author));
    $group->setOwner($author);
    $source = (new Source())->setLabel('Orders');
    $group->addSource($source);

    return [$source, new User('editor@example.test')];
  }

  private function access(User $user): CollectionAccess
  {
    $roles = new OrganizationRoles(Stub::make(Connection::class, ['fetchOne' => 'editor', 'fetchFirstColumn' => ['editor']]));

    return new CollectionAccess($roles, Stub::make(Security::class, ['getUser' => $user]), new Permissions($roles));
  }
}
