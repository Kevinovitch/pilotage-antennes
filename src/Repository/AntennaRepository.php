<?php

declare(strict_types=1);

namespace App\Repository;

use App\Dto\ListAntennasQuery;
use App\Entity\Antenna;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Antenna>
 */
final class AntennaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Antenna::class);
    }

    /**
     * @return list<Antenna>
     */
    public function findPage(ListAntennasQuery $query): array
    {
        return $this->createFilteredQueryBuilder($query)
            // Total order (id is unique): an antenna is never seen twice nor skipped across pages
            ->orderBy('a.createdAt', \SortDirection::Ascending)
            ->addOrderBy('a.id', \SortDirection::Ascending)
            ->setFirstResult($query->offset())
            ->setMaxResults($query->limit)
            ->getQuery()
            ->getResult();
    }

    public function countMatching(ListAntennasQuery $query): int
    {
        return (int) $this->createFilteredQueryBuilder($query)
            ->select('COUNT(a.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    // Shared by the page and its count, so that the total can never diverge from the page
    private function createFilteredQueryBuilder(ListAntennasQuery $query): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('a');

        if (null !== $query->city) {
            $queryBuilder->andWhere('a.city = :city')->setParameter('city', $query->city);
        }
        if (null !== $status = $query->antennaStatus()) {
            $queryBuilder->andWhere('a.status = :status')->setParameter('status', $status);
        }

        return $queryBuilder;
    }
}
