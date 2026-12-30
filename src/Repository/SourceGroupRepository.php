<?php

namespace App\Repository;

use App\Entity\SourceGroup;
use App\Entity\Team;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SourceGroup>
 *
 * @method SourceGroup|null find($id, $lockMode = null, $lockVersion = null)
 * @method SourceGroup|null findOneBy(array $criteria, array $orderBy = null)
 * @method SourceGroup[]    findAll()
 * @method SourceGroup[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SourceGroupRepository extends ServiceEntityRepository
{
    use FindsByUuid;

    /** Sortable columns of a group's collections, see searchOfTeam(). */
    public const array TEAM_SORTS = ['name' => 'g.name', 'sources' => 'sources'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SourceGroup::class);
    }

    /** @param string $name part of the name, any case; empty for all */
    public function countOfTeam(Team $team, string $name = ''): int
    {
        return (int) $this->ofTeam($team, $name)->select('COUNT(g.id)')->getQuery()->getSingleScalarResult();
    }

    /** @return list<array{uuid: string, name: string, sources: int}> */
    public function searchOfTeam(Team $team, string $name, string $sort, bool $descending, int $limit, int $offset): array
    {
        return $this->ofTeam($team, $name)
            ->select('g.uuid', 'g.name', 'SIZE(g.sources) AS sources')
            ->orderBy(self::TEAM_SORTS[$sort], $descending ? 'DESC' : 'ASC')
            // Equal rows keep one order from a page to the next.
            ->addOrderBy('g.id', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getArrayResult();
    }

    private function ofTeam(Team $team, string $name): QueryBuilder
    {
        $query = $this->createQueryBuilder('g')->andWhere(':team MEMBER OF g.teams')->setParameter('team', $team);
        if ($name !== '') {
            // What the user types is text, not a pattern.
            $query->andWhere('LOWER(g.name) LIKE LOWER(:name)')->setParameter('name', '%'.addcslashes($name, '%_\\').'%');
        }

        return $query;
    }

    public function add(SourceGroup $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(SourceGroup $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

//    /**
//     * @return SourceGroup[] Returns an array of SourceGroup objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('s')
//            ->andWhere('s.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('s.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?SourceGroup
//    {
//        return $this->createQueryBuilder('s')
//            ->andWhere('s.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
