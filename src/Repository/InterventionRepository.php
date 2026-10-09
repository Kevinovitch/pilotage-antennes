<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Antenna;
use App\Entity\Intervention;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Intervention>
 */
final class InterventionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Intervention::class);
    }

    public function findActiveFor(Antenna $antenna): ?Intervention
    {
        return $this->findOneBy(['antenna' => $antenna, 'endedAt' => null]);
    }

    /**
     * Latest intervention of each given antenna, in a single query whatever their number.
     *
     * @param list<Antenna> $antennas
     *
     * @return array<string, Intervention> indexed by antenna id (RFC 4122)
     */
    public function findLatestByAntenna(array $antennas): array
    {
        if ([] === $antennas) {
            return [];
        }

        $mapping = $this->createResultSetMappingBuilder('i');
        // Same direction on both indexed columns: the (antenna_id, created_at) index is scanned backward.
        // id DESC breaks ties between interventions created within the same second (UUID v7 are time-ordered).
        $sql = \sprintf(
            'SELECT DISTINCT ON (i.antenna_id) %s FROM intervention i WHERE i.antenna_id IN (:ids) ORDER BY i.antenna_id DESC, i.created_at DESC, i.id DESC',
            $mapping->generateSelectClause(),
        );

        /** @var list<Intervention> $interventions */
        $interventions = $this->getEntityManager()
            ->createNativeQuery($sql, $mapping)
            ->setParameter('ids', array_map(static fn (Antenna $antenna): string => $antenna->getId()->toRfc4122(), $antennas), ArrayParameterType::STRING)
            ->getResult();

        $latest = [];
        foreach ($interventions as $intervention) {
            $latest[$intervention->getAntenna()->getId()->toRfc4122()] = $intervention;
        }

        return $latest;
    }
}
