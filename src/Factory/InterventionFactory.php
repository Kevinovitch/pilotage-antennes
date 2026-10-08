<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Intervention;
use App\Enum\InterventionPriority;
use Zenstruck\Foundry\Object\Instantiator;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Intervention>
 */
final class InterventionFactory extends PersistentObjectFactory
{
    private const array DESCRIPTIONS = [
        'Remplacement du module radio',
        'Panne d\'alimentation électrique',
        'Câble coaxial endommagé',
        'Mise à jour du firmware',
        'Réalignement de l\'antenne après intempéries',
        'Remplacement de la carte de bande de base',
        'Défaut de climatisation de la baie',
        'Liaison fibre coupée',
        'Contrôle préventif annuel',
    ];

    public static function class(): string
    {
        return Intervention::class;
    }

    protected function defaults(): array
    {
        return [
            'antenna' => AntennaFactory::new(),
            'description' => self::faker()->randomElement(self::DESCRIPTIONS),
            'technicianIdentity' => self::faker()->name(),
            'priority' => self::faker()->randomElement(InterventionPriority::cases()),
            'createdAt' => \DateTimeImmutable::createFromMutable(
                self::faker()->dateTimeBetween('2026-01-01', '2026-09-30', 'UTC'),
            ),
            'endedAt' => null,
        ];
    }

    protected function initialize(): static
    {
        return $this
            // endedAt is not a constructor argument: it goes through close(), never through reflection
            ->instantiateWith(Instantiator::withConstructor()->allowExtra('endedAt'))
            ->afterInstantiate(static function (Intervention $intervention, array $attributes): void {
                if ($attributes['endedAt'] instanceof \DateTimeImmutable) {
                    $intervention->close($attributes['endedAt']);
                }
            });
    }
}
