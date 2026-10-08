<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Antenna;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Antenna>
 */
final class AntennaFactory extends PersistentObjectFactory
{
    private const array CITIES = [
        'Bordeaux', 'Lille', 'Lyon', 'Marseille', 'Montpellier',
        'Nantes', 'Nice', 'Paris', 'Strasbourg', 'Toulouse',
    ];

    private const array ZONES = ['CENT', 'GARE', 'NORD', 'PARC', 'PART', 'PORT', 'RIVE', 'ZONE'];

    public static function class(): string
    {
        return Antenna::class;
    }

    protected function defaults(): array
    {
        return [
            'city' => self::faker()->randomElement(self::CITIES),
            'createdAt' => \DateTimeImmutable::createFromMutable(
                self::faker()->dateTimeBetween('2023-01-01', '2025-12-31', 'UTC'),
            ),
        ];
    }

    protected function initialize(): static
    {
        // The name is built from the final city, so that a city given by a test still gets a matching name
        return $this->beforeInstantiate(static function (array $parameters): array {
            if (!isset($parameters['name']) && \is_string($parameters['city'])) {
                $parameters['name'] = \sprintf(
                    '%s-%s-%s',
                    mb_strtoupper(mb_substr($parameters['city'], 0, 3)),
                    self::ZONES[self::faker()->numberBetween(0, \count(self::ZONES) - 1)],
                    self::faker()->unique()->numerify('####'),
                );
            }

            return $parameters;
        });
    }
}
