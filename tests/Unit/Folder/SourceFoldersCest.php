<?php

declare(strict_types=1);

namespace Tests\Unit\Folder;

use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Folder\SourceFolders;
use Tests\Support\UnitTester;
use App\Translation\UserRuntimeException;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;

final class SourceFoldersCest
{
  public function createsNestedFoldersUpToThreeLevels(UnitTester $I): void
  {
    $group = (new SourceGroup())->setName('API');
    $folders = $this->folders();
    $api = $folders->create($group, '  API   v2 ');
    $users = $folders->create($group, 'Users', $api);
    $admin = $folders->create($group, 'Admin', $users);

    $I->assertSame('API v2', $api->getName());
    $I->assertSame('API v2 / Users / Admin', (string) $admin);
    $I->assertSame(3, $admin->getDepth());
    $I->assertSame([$api], $group->getRootFolders());
    $this->refuses($I, 'folder.error.too_deep', static fn () => $folders->create($group, 'Deeper', $admin));
  }

  public function refusesBadNamesAndDuplicatesAmongSiblings(UnitTester $I): void
  {
    $group = (new SourceGroup())->setName('API');
    $folders = $this->folders();
    $api = $folders->create($group, 'API');

    $this->refuses($I, 'folder.error.name', static fn () => $folders->create($group, '   '));
    $this->refuses($I, 'folder.error.slash', static fn () => $folders->create($group, 'a/b'));
    $this->refuses($I, 'folder.error.name_taken', static fn () => $folders->create($group, 'api'));
    // The same name elsewhere is fine.
    $I->assertSame('API', $folders->create($group, 'API', $api)->getName());
  }

  public function movesAFolderWithoutCyclesNorTooDeep(UnitTester $I): void
  {
    $group = (new SourceGroup())->setName('API');
    $folders = $this->folders();
    $a = $folders->create($group, 'A');
    $b = $folders->create($group, 'B', $a);
    $c = $folders->create($group, 'C');
    $d = $folders->create($group, 'D', $c);

    $this->refuses($I, 'folder.error.inside_itself', static fn () => $folders->update($a, 'A', $b));
    $this->refuses($I, 'folder.error.inside_itself', static fn () => $folders->update($a, 'A', $a));
    // A with B under D: four levels.
    $this->refuses($I, 'folder.error.too_deep', static fn () => $folders->update($a, 'A', $d));

    $folders->update($a, 'Renamed', $c);
    $I->assertSame('C / Renamed / B', (string) $b);
    $I->assertSame([$c], $group->getRootFolders());
    $I->assertSame(3, $c->getHeight());

    $other = (new SourceGroup())->setName('Other');
    $foreign = $folders->create($other, 'Foreign');
    $this->refuses($I, 'folder.error.other_collection', static fn () => $folders->update($a, 'A', $foreign));
  }

  public function deletingAFolderMovesItsContentsUp(UnitTester $I): void
  {
    $group = (new SourceGroup())->setName('API');
    $folders = $this->folders();
    $parent = $folders->create($group, 'Parent');
    $deleted = $folders->create($group, 'Deleted', $parent);
    $child = $folders->create($group, 'Same', $deleted);
    $sibling = $folders->create($group, 'Same', $parent);
    $source = (new Source())->setLabel('Users');
    $group->addSource($source);
    $folders->moveSource($source, $deleted);
    $I->assertSame($deleted, $source->getFolder());
    $I->assertSame(1, $parent->countSources());

    $folders->delete($deleted);

    $I->assertSame($parent, $source->getFolder());
    $I->assertSame($parent, $child->getParent());
    $I->assertSame('Same (2)', $child->getName());
    $I->assertSame('Same', $sibling->getName());
    $I->assertNotContains($deleted, $group->getFolders()->toArray());
    $I->assertNotContains($deleted, $parent->getChildren()->toArray());
  }

  public function aSourceStaysInItsOwnCollection(UnitTester $I): void
  {
    $group = (new SourceGroup())->setName('API');
    $other = (new SourceGroup())->setName('Other');
    $folders = $this->folders();
    $folder = $folders->create($group, 'Folder');
    $foreign = $folders->create($other, 'Foreign');
    $source = (new Source())->setLabel('Users');
    $group->addSource($source);

    $this->refuses($I, 'folder.error.other_collection', static fn () => $folders->moveSource($source, $foreign));
    $folders->moveSource($source, $folder);
    $I->assertSame([$source], $folder->getSources()->toArray());
    $I->assertSame([], $group->getRootSources());

    // Another collection clears the folder.
    $source->setSourceGroup($other);
    $I->assertNull($source->getFolder());
    $I->assertSame([], $folder->getSources()->toArray());
  }

  private function folders(): SourceFolders
  {
    return new SourceFolders(Stub::makeEmpty(EntityManagerInterface::class));
  }

  private function refuses(UnitTester $I, string $key, callable $change): void
  {
    try {
      $change();
      $I->fail("Expected $key");
    } catch (UserRuntimeException $exception) {
      $I->assertSame($key, $exception->getMessage());
    }
  }
}
