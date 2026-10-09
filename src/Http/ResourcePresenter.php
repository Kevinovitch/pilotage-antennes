<?php

declare(strict_types=1);

namespace App\Http;

use App\Dto\ListAntennasQuery;
use App\Entity\Antenna;
use App\Entity\Intervention;

/**
 * Builds the JSON representation of the API resources, the single place where their format is defined.
 */
final readonly class ResourcePresenter
{
    /**
     * @param list<Antenna>               $antennas
     * @param array<string, Intervention> $latestInterventions indexed by antenna id (RFC 4122)
     *
     * @return array<string, mixed>
     */
    public function antennaList(ListAntennasQuery $query, array $antennas, array $latestInterventions, int $total): array
    {
        return [
            'data' => array_map(
                fn (Antenna $antenna): array => $this->antenna($antenna, $latestInterventions[$antenna->getId()->toRfc4122()] ?? null),
                $antennas,
            ),
            'meta' => [
                'page' => $query->page,
                'limit' => $query->limit,
                'total' => $total,
                'total_pages' => $query->totalPages($total),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function antenna(Antenna $antenna, ?Intervention $lastIntervention): array
    {
        return [
            'id' => $antenna->getId()->toRfc4122(),
            'name' => $antenna->getName(),
            'city' => $antenna->getCity(),
            'status' => $antenna->getStatus()->value,
            'created_at' => self::formatDate($antenna->getCreatedAt()),
            'last_intervention' => null === $lastIntervention ? null : $this->intervention($lastIntervention),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function intervention(Intervention $intervention): array
    {
        return [
            'id' => $intervention->getId()->toRfc4122(),
            'description' => $intervention->getDescription(),
            'technician_identity' => $intervention->getTechnicianIdentity(),
            'priority' => $intervention->getPriority()->value,
            'created_at' => self::formatDate($intervention->getCreatedAt()),
            'ended_at' => null === $intervention->getEndedAt() ? null : self::formatDate($intervention->getEndedAt()),
        ];
    }

    // Converted explicitly: the offset read from the database depends on the session time zone
    private static function formatDate(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
