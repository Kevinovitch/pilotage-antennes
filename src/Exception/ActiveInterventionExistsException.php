<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\Uid\Uuid;

final class ActiveInterventionExistsException extends \DomainException
{
    /**
     * The active intervention is unknown when the conflict comes from the database index: the transaction was rolled back.
     */
    public function __construct(Uuid $antennaId, ?Uuid $activeInterventionId, ?\Throwable $previous = null)
    {
        parent::__construct(
            null === $activeInterventionId
                ? \sprintf('Antenna %s already has an active intervention.', $antennaId)
                : \sprintf('Antenna %s already has an active intervention (%s).', $antennaId, $activeInterventionId),
            previous: $previous,
        );
    }
}
