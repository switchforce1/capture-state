<?php

namespace App\Repository;

use App\Entity\Source;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Tag>
 *
 * @method Tag|null find($id, $lockMode = null, $lockVersion = null)
 * @method Tag|null findOneBy(array $criteria, array $orderBy = null)
 * @method Tag[]    findAll()
 * @method Tag[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class TagRepository extends ServiceEntityRepository
{
    use FindsByUuid;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Tag::class);
    }

    public function add(Tag $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Tag $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

  /**
   * For a form: the tags the user may use (TagAccess::isSharedWith()), and those the source already has,
   * which saving it again must not drop. The filter alone also lets through those of every source they see.
   */
  public function offeredTo(QueryBuilder $queryBuilder, User $user, ?Source $source = null): QueryBuilder
  {
    $alias = $queryBuilder->getRootAliases()[0];
    $kept = $source?->getId() !== null;
    $queryBuilder
      ->leftJoin("$alias.organization", 'tag_organization')
      ->leftJoin("$alias.team", 'tag_team')
      ->andWhere(sprintf(
        '%1$s.owner = :tag_user'
          .' OR (%1$s.origin = :tag_administrator AND tag_organization.id IS NULL)'
          .' OR (tag_organization.id IS NOT NULL AND (tag_organization.owner = :tag_user'
          .' OR (tag_team.id IS NOT NULL AND :tag_user MEMBER OF tag_team.members)'
          .' OR (tag_team.id IS NULL AND (:tag_user MEMBER OF tag_organization.members'
          .' OR EXISTS (SELECT tag_any_team.id FROM %2$s tag_any_team WHERE tag_any_team.organization = tag_organization AND :tag_user MEMBER OF tag_any_team.members)))))'
          .'%3$s',
        $alias,
        Team::class,
        $kept ? " OR :tag_source MEMBER OF $alias.sources" : '',
      ))
      ->setParameter('tag_user', $user)
      ->setParameter('tag_administrator', Tag::BY_ADMINISTRATOR);
    if ($kept) {
      $queryBuilder->setParameter('tag_source', $source);
    }

    return $queryBuilder;
  }
}
