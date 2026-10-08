<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Antenna;
use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

use function Zenstruck\Foundry\faker;
use function Zenstruck\Foundry\Persistence\flush_after;

final class AppFixtures extends Fixture
{
    private const int ANTENNA_COUNT = 300;
    private const int MAX_INTERVENTIONS_PER_ANTENNA = 4;
    private const int DOWN_PERCENTAGE = 20;

    // Fixed past dates keep the data reproducible, and any intervention later created
    // through the API is always the most recent of its antenna
    private const string HISTORY_START = '2026-01-01T00:00:00+00:00';
    private const int MAX_START_OFFSET_DAYS = 150;

    public function load(ObjectManager $manager): void
    {
        flush_after(function (): void {
            foreach (AntennaFactory::createMany(self::ANTENNA_COUNT) as $antenna) {
                $this->createHistory($antenna);
            }
        });
    }

    /**
     * Each intervention starts after the antenna's creation and after the previous closure,
     * a few minutes at least apart since dates are stored to the second.
     */
    private function createHistory(Antenna $antenna): void
    {
        $count = faker()->numberBetween(0, self::MAX_INTERVENTIONS_PER_ANTENNA);
        $isDown = $count > 0 && faker()->boolean(self::DOWN_PERCENTAGE);

        $cursor = max($antenna->getCreatedAt(), new \DateTimeImmutable(self::HISTORY_START))
            ->modify(\sprintf('+%d days', faker()->numberBetween(0, self::MAX_START_OFFSET_DAYS)));

        for ($i = 1; $i <= $count; ++$i) {
            $createdAt = $cursor->modify(\sprintf('+%d seconds', faker()->numberBetween(3_600, 25 * 86_400)));
            $endedAt = $createdAt->modify(\sprintf('+%d seconds', faker()->numberBetween(15 * 60, 3 * 86_400)));
            $isActive = $isDown && $i === $count;

            InterventionFactory::createOne([
                'antenna' => $antenna,
                'createdAt' => $createdAt,
                'endedAt' => $isActive ? null : $endedAt,
            ]);

            $cursor = $endedAt;
        }
    }
}
