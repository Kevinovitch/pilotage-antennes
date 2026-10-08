<?php

declare(strict_types=1);

namespace App\Enum;

enum InterventionPriority: string
{
    case Low = 'LOW';
    case Medium = 'MEDIUM';
    case High = 'HIGH';
}
