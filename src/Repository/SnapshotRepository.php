<?php

namespace App\Repository;

use App\Entity\Snapshot;
use App\Entity\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Snapshot>
 *
 * @method Snapshot|null find($id, $lockMode = null, $lockVersion = null)
 * @method Snapshot|null findOneBy(array $criteria, array $orderBy = null)
 * @method Snapshot[]    findAll()
 * @method Snapshot[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SnapshotRepository extends ServiceEntityRepository
{
    use FindsByUuid;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Snapshot::class);
    }

    /**
     * @param list<int> $sourceIds
     * @return array<int, int>
     */
    public function countBySourceIds(array $sourceIds): array
    {
        if ($sourceIds === []) {
            return [];
        }

        $counts = $this->createQueryBuilder('snapshot')
            ->select('IDENTITY(snapshot.source) AS sourceId', 'COUNT(snapshot.id) AS total')
            ->where('snapshot.source IN (:sourceIds)')
            ->setParameter('sourceIds', $sourceIds)
            ->groupBy('snapshot.source')
            ->getQuery()
            ->getArrayResult();

        return array_map('intval', array_column($counts, 'total', 'sourceId'));
    }

    /** The last capture of a source, the one a new capture follows. */
    /** @param string|false|null $environment the environment's name, null for none, false for any */
    public function findLatestOf(Source $source, string|false|null $environment = false): ?Snapshot
    {
        $query = $this->createQueryBuilder('snapshot')
            ->andWhere('snapshot.source = :source')
            // A restricted capture is not compared with, nor shares its content, behind others' backs.
            ->andWhere("snapshot.visibility = 'inherit'")
            ->setParameter('source', $source);
        self::sameEnvironment($query, $environment);

        return $query
            ->orderBy('snapshot.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The capture of the same source just before $current, taken alone or with its
     * collection, in the same environment: staging is compared with staging.
     */
    public function findPrevious(Snapshot $current): ?Snapshot
    {
        $query = $this->createQueryBuilder('snapshot');
        self::sameEnvironment($query, $current->getEnvironmentName());

        return $query
            ->andWhere('snapshot.source = :source')
            ->andWhere("snapshot.visibility = 'inherit'")
            ->andWhere('snapshot.id < :current')
            ->setParameter('source', $current->getSource())
            ->setParameter('current', $current->getId())
            ->orderBy('snapshot.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Captures of a source to choose a reference from, newest first, without their (large) contents.
     *
     * @return list<array{id: int, uuid: string, createdAt: \DateTimeInterface, groupName: ?string}>
     */
    public function listReferences(Source $source, int $limit, ?int $id = null): array
    {
        $query = $this->createQueryBuilder('snapshot')
            ->select('snapshot.id', 'snapshot.uuid', 'snapshot.createdAt', 'groupSnapshot.name AS groupName')
            ->leftJoin('snapshot.sourceGroupSnapshot', 'groupSnapshot')
            ->andWhere('snapshot.source = :source')
            ->setParameter('source', $source)
            ->orderBy('snapshot.id', 'DESC')
            ->setMaxResults($limit);
        if ($id !== null) {
            $query->andWhere('snapshot.id = :id')->setParameter('id', $id);
        }

        return $query->getQuery()->getArrayResult();
    }

    public function add(Snapshot $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(Snapshot $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

//    /**
//     * @return Snapshot[] Returns an array of Snapshot objects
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

//    public function findOneBySomeField($value): ?Snapshot
//    {
//        return $this->createQueryBuilder('s')
//            ->andWhere('s.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }

    /** @param string|false|null $environment the environment's name, null for none, false for any */
    public static function sameEnvironment(\Doctrine\ORM\QueryBuilder $query, string|false|null $environment, string $alias = 'snapshot'): void
    {
        if ($environment === null) {
            $query->andWhere("$alias.environmentName IS NULL");
        } elseif ($environment !== false) {
            $query->andWhere("$alias.environmentName = :environmentName")->setParameter('environmentName', $environment);
        }
    }
}
