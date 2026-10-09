<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\Uid\Uuid;

final class AntennaNotFoundException extends \DomainException
{
    public function __construct(Uuid $antennaId)
    {
        parent::__construct(\sprintf('Antenna %s not found.', $antennaId));
    }
}
