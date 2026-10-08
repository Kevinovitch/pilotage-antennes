<?php

declare(strict_types=1);

namespace App\Enum;

enum AntennaStatus: string
{
    case Up = 'UP';
    case Down = 'DOWN';
}
