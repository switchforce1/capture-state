<?php

declare(strict_types=1);

namespace App\Folder;

use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creates, renames, moves and deletes the folders of a collection, and moves
 * its sources between them. Errors are UserRuntimeException with a key under
 * folder.error.*. Every change is flushed.
 */
final class SourceFolders
{
  public function __construct(private readonly EntityManagerInterface $entityManager)
  {
  }

  public function create(SourceGroup $group, string $name, ?SourceFolder $parent = null): SourceFolder
  {
    if ($group->getFolders()->count() >= SourceFolder::MAX_PER_COLLECTION) {
      throw new UserRuntimeException('folder.error.too_many', ['max' => SourceFolder::MAX_PER_COLLECTION]);
    }
    $name = $this->name($name);
    $this->checkParent($group, $parent);
    if ($parent !== null && $parent->getDepth() >= SourceFolder::MAX_DEPTH) {
      throw new UserRuntimeException('folder.error.too_deep', ['max' => SourceFolder::MAX_DEPTH]);
    }
    $this->checkUnique($group, $name, $parent, null);
    $folder = new SourceFolder($group, $name, $parent);
    $this->entityManager->persist($folder);
    $this->entityManager->flush();

    return $folder;
  }

  /** Renames it and moves it, with its subfolders and sources, under $parent (null: the root). */
  public function update(SourceFolder $folder, string $name, ?SourceFolder $parent): void
  {
    $group = $folder->getSourceGroup();
    $name = $this->name($name);
    $this->checkParent($group, $parent);
    if ($parent !== null && $folder->contains($parent)) {
      throw new UserRuntimeException('folder.error.inside_itself');
    }
    if (($parent?->getDepth() ?? 0) + $folder->getHeight() > SourceFolder::MAX_DEPTH) {
      throw new UserRuntimeException('folder.error.too_deep', ['max' => SourceFolder::MAX_DEPTH]);
    }
    $this->checkUnique($group, $name, $parent, $folder);
    $folder->rename($name);
    if ($parent !== $folder->getParent()) {
      $folder->moveTo($parent);
    }
    $this->entityManager->flush();
  }

  /**
   * Deletes it; its sources and subfolders go up to its parent folder, or to
   * the root of the collection. A subfolder whose name is already taken there
   * gets a numbered name.
   */
  public function delete(SourceFolder $folder): void
  {
    $parent = $folder->getParent();
    $group = $folder->getSourceGroup();
    foreach ($folder->getSources()->toArray() as $source) {
      $source->setFolder($parent);
    }
    foreach ($folder->getChildren()->toArray() as $child) {
      $child->moveTo($parent);
      $name = $child->getName();
      for ($number = 2; $this->taken($group, $name, $parent, $child); ++$number) {
        $name = mb_substr($child->getName(), 0, SourceFolder::MAX_NAME_LENGTH - 6).' ('.$number.')';
      }
      $child->rename($name);
    }
    $folder->moveTo(null);
    $group->removeFolder($folder);
    $this->entityManager->remove($folder);
    $this->entityManager->flush();
  }

  /** Puts the source in a folder of its collection, or at its root. */
  public function moveSource(Source $source, ?SourceFolder $folder): void
  {
    if ($folder !== null && $folder->getSourceGroup() !== $source->getSourceGroup()) {
      throw new UserRuntimeException('folder.error.other_collection');
    }
    $source->setFolder($folder);
    $this->entityManager->flush();
  }

  private function name(string $name): string
  {
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '' || mb_strlen($name) > SourceFolder::MAX_NAME_LENGTH) {
      throw new UserRuntimeException('folder.error.name', ['max' => SourceFolder::MAX_NAME_LENGTH]);
    }
    // « / » separates the folders of a path.
    if (str_contains($name, '/')) {
      throw new UserRuntimeException('folder.error.slash');
    }

    return $name;
  }

  private function checkParent(SourceGroup $group, ?SourceFolder $parent): void
  {
    if ($parent !== null && $parent->getSourceGroup() !== $group) {
      throw new UserRuntimeException('folder.error.other_collection');
    }
  }

  private function checkUnique(SourceGroup $group, string $name, ?SourceFolder $parent, ?SourceFolder $self): void
  {
    if ($this->taken($group, $name, $parent, $self)) {
      throw new UserRuntimeException('folder.error.name_taken', ['name' => $name]);
    }
  }

  /** Whether another folder under $parent already has this name, case ignored. */
  private function taken(SourceGroup $group, string $name, ?SourceFolder $parent, ?SourceFolder $self): bool
  {
    foreach ($group->getFolders() as $folder) {
      if ($folder !== $self && $folder->getParent() === $parent && mb_strtolower($folder->getName()) === mb_strtolower($name)) {
        return true;
      }
    }

    return false;
  }
}
