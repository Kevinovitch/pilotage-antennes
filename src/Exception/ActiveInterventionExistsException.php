<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\Uid\Uuid;

final class ActiveInterventionExistsException extends \DomainException
{
    public function __construct(Uuid $antennaId, Uuid $activeInterventionId)
    {
        parent::__construct(\sprintf('Antenna %s already has an active intervention (%s).', $antennaId, $activeInterventionId));
    }
}
