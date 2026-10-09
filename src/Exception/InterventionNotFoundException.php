<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\Uid\Uuid;

final class InterventionNotFoundException extends \DomainException
{
    public function __construct(Uuid $interventionId)
    {
        parent::__construct(\sprintf('Intervention %s not found.', $interventionId));
    }
}
