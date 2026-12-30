<?php

namespace App\Repository;

use App\Entity\SourceGroup;
use App\Entity\SourceGroupSnapshot;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SourceGroupSnapshot>
 *
 * @method SourceGroupSnapshot|null find($id, $lockMode = null, $lockVersion = null)
 * @method SourceGroupSnapshot|null findOneBy(array $criteria, array $orderBy = null)
 * @method SourceGroupSnapshot[]    findAll()
 * @method SourceGroupSnapshot[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SourceGroupSnapshotRepository extends ServiceEntityRepository
{
    use FindsByUuid;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SourceGroupSnapshot::class);
    }

    /**
     * Captures of a collection to choose a reference from, newest first. Empty ones cannot be compared.
     *
     * @return list<array{id: int, uuid: string, name: ?string, createdAt: \DateTimeInterface, total: int}>
     */
    public function listReferences(SourceGroup $sourceGroup, int $limit, ?int $id = null): array
    {
        $query = $this->createQueryBuilder('groupSnapshot')
            ->select('groupSnapshot.id', 'groupSnapshot.uuid', 'groupSnapshot.name', 'MIN(snapshot.createdAt) AS createdAt', 'COUNT(snapshot.id) AS total')
            ->join('groupSnapshot.snapshots', 'snapshot')
            ->andWhere('groupSnapshot.sourceGroup = :group')
            ->setParameter('group', $sourceGroup)
            ->groupBy('groupSnapshot.id', 'groupSnapshot.uuid', 'groupSnapshot.name')
            ->orderBy('groupSnapshot.id', 'DESC')
            ->setMaxResults($limit);
        if ($id !== null) {
            $query->andWhere('groupSnapshot.id = :id')->setParameter('id', $id);
        }

        // Doctrine does not convert the result of MIN().
        return array_map(static fn (array $row): array => [
            'createdAt' => $row['createdAt'] instanceof \DateTimeInterface ? $row['createdAt'] : new \DateTimeImmutable($row['createdAt']),
            'total' => (int) $row['total'],
        ] + $row, $query->getQuery()->getArrayResult());
    }

    public function add(SourceGroupSnapshot $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(SourceGroupSnapshot $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * The most recent capture of the same collection, before $current, that holds at least one source capture.
     */
    public function findPreviousWithSnapshots(SourceGroupSnapshot $current): ?SourceGroupSnapshot
    {
        $query = $this->createQueryBuilder('groupSnapshot');
        // In the same environment: staging is compared with staging.
        SnapshotRepository::sameEnvironment($query, $current->getEnvironmentName(), 'groupSnapshot');

        return $query
            ->andWhere('groupSnapshot.sourceGroup = :group')
            ->andWhere('groupSnapshot.id < :current')
            ->andWhere('EXISTS (SELECT snapshot.id FROM App\\Entity\\Snapshot snapshot WHERE snapshot.sourceGroupSnapshot = groupSnapshot)')
            ->setParameter('group', $current->getSourceGroup())
            ->setParameter('current', $current->getId())
            ->orderBy('groupSnapshot.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

//    /**
//     * @return SourceGroupSnapshot[] Returns an array of SourceGroupSnapshot objects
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

//    public function findOneBySomeField($value): ?SourceGroupSnapshot
//    {
//        return $this->createQueryBuilder('s')
//            ->andWhere('s.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
