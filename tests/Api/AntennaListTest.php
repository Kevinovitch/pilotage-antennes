<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Dto\ListAntennasQuery;
use App\Entity\Antenna;
use App\Entity\Intervention;
use App\Enum\InterventionPriority;
use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;

final class AntennaListTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testElementsFollowTheDocumentedFormat(): void
    {
        // Non-UTC offsets on input prove that the API converts every date to UTC
        $down = AntennaFactory::createOne([
            'name' => 'LYO-PART-0042',
            'city' => 'Lyon',
            'createdAt' => new \DateTimeImmutable('2025-09-14 10:12:00+02:00'),
        ]);
        $intervention = InterventionFactory::createOne([
            'antenna' => $down,
            'description' => 'Remplacement du module radio',
            'technicianIdentity' => 'Camille Martin',
            'priority' => InterventionPriority::High,
            'createdAt' => new \DateTimeImmutable('2026-10-07 11:30:00+02:00'),
        ]);
        $up = AntennaFactory::createOne([
            'name' => 'LYO-GARE-0001',
            'city' => 'Lyon',
            'createdAt' => new \DateTimeImmutable('2025-09-15 08:00:00-05:00'),
        ]);

        self::assertSame([
            'data' => [
                [
                    'id' => $down->getId()->toRfc4122(),
                    'name' => 'LYO-PART-0042',
                    'city' => 'Lyon',
                    'status' => 'DOWN',
                    'created_at' => '2025-09-14T08:12:00+00:00',
                    'last_intervention' => [
                        'id' => $intervention->getId()->toRfc4122(),
                        'description' => 'Remplacement du module radio',
                        'technician_identity' => 'Camille Martin',
                        'priority' => 'HIGH',
                        'created_at' => '2026-10-07T09:30:00+00:00',
                        'ended_at' => null,
                    ],
                ],
                [
                    'id' => $up->getId()->toRfc4122(),
                    'name' => 'LYO-GARE-0001',
                    'city' => 'Lyon',
                    'status' => 'UP',
                    'created_at' => '2025-09-15T13:00:00+00:00',
                    'last_intervention' => null,
                ],
            ],
            'meta' => ['page' => 1, 'limit' => 50, 'total' => 2, 'total_pages' => 1],
        ], $this->getList(''));
        self::assertResponseHeaderSame('Content-Type', 'application/json');
    }

    public function testClosedInterventionShowsItsEndDateInUtc(): void
    {
        $antenna = AntennaFactory::createOne();
        InterventionFactory::createOne([
            'antenna' => $antenna,
            'createdAt' => new \DateTimeImmutable('2026-03-01 08:00:00+01:00'),
            'endedAt' => new \DateTimeImmutable('2026-03-01 18:45:00+01:00'),
        ]);

        self::assertSame('2026-03-01T17:45:00+00:00', $this->getLastIntervention('')['ended_at']);
    }

    public function testListIsPublic(): void
    {
        $this->client->request('GET', '/api/antennas');

        self::assertArrayNotHasKey('HTTP_AUTHORIZATION', $this->client->getRequest()->server->all());
        self::assertResponseStatusCodeSame(200);
    }

    public function testFiltersByCityAndStatus(): void
    {
        $lyonUp = AntennaFactory::createOne(['city' => 'Lyon']);
        $lyonDown = AntennaFactory::createOne(['city' => 'Lyon']);
        InterventionFactory::createOne(['antenna' => $lyonDown]);
        $parisDown = AntennaFactory::createOne(['city' => 'Paris']);
        InterventionFactory::createOne(['antenna' => $parisDown]);

        self::assertEqualsCanonicalizing([self::id($lyonUp), self::id($lyonDown)], $this->getIds('?city=Lyon'));
        self::assertEqualsCanonicalizing([self::id($lyonDown), self::id($parisDown)], $this->getIds('?status=DOWN'));
        self::assertSame([self::id($lyonDown)], $this->getIds('?city=Lyon&status=DOWN'));
        self::assertSame(['page' => 1, 'limit' => 50, 'total' => 1, 'total_pages' => 1], $this->getList('?city=Lyon&status=DOWN')['meta']);
        self::assertSame([], $this->getIds('?city=Marseille'));
    }

    public function testPaginationMeta(): void
    {
        AntennaFactory::createMany(5);

        $page = $this->getList('?page=3&limit=2');

        self::assertIsArray($page['data']);
        self::assertCount(1, $page['data']);
        self::assertSame(['page' => 3, 'limit' => 2, 'total' => 5, 'total_pages' => 3], $page['meta']);
    }

    public function testPageBeyondTheLastIsEmpty(): void
    {
        AntennaFactory::createMany(5);

        self::assertSame([
            'data' => [],
            'meta' => ['page' => 4, 'limit' => 2, 'total' => 5, 'total_pages' => 3],
        ], $this->getList('?page=4&limit=2'));
    }

    public function testEmptyListHasNoPage(): void
    {
        self::assertSame([
            'data' => [],
            'meta' => ['page' => 1, 'limit' => 50, 'total' => 0, 'total_pages' => 0],
        ], $this->getList(''));
    }

    public function testHighestAllowedPageDoesNotOverflow(): void
    {
        self::assertSame(intdiv(\PHP_INT_MAX, ListAntennasQuery::MAX_LIMIT), ListAntennasQuery::MAX_PAGE);

        $this->getList('?limit=200&page='.ListAntennasQuery::MAX_PAGE);

        self::assertResponseStatusCodeSame(200);
    }

    public function testPagesFollowATotalAndStableOrder(): void
    {
        $tie = new \DateTimeImmutable('2025-06-01 12:00:00+00:00');
        $earlier = new \DateTimeImmutable('2024-01-01 00:00:00+00:00');
        // Ids grow with creation; the latest created get the earliest date, so neither id nor insertion order alone gives the expected order
        $antennas = [
            new Antenna('TIE-1', 'Lyon', $tie),
            new Antenna('TIE-2', 'Lyon', $tie),
            new Antenna('TIE-3', 'Lyon', $tie),
            new Antenna('TIE-4', 'Lyon', $tie),
            new Antenna('EARLY-1', 'Lyon', $earlier),
            new Antenna('EARLY-2', 'Lyon', $earlier),
        ];
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach (array_reverse($antennas) as $antenna) {
            $entityManager->persist($antenna);
            $entityManager->flush();
        }

        $seen = [];
        for ($page = 1; $page <= 3; ++$page) {
            $seen = [...$seen, ...$this->getIds('?limit=2&page='.$page)];
        }

        $expected = [$antennas[4], $antennas[5], $antennas[0], $antennas[1], $antennas[2], $antennas[3]];
        self::assertSame(array_map(self::id(...), $expected), $seen);
    }

    public function testLastInterventionIsTheMostRecentOne(): void
    {
        $antenna = AntennaFactory::createOne();
        InterventionFactory::createOne([
            'antenna' => $antenna,
            'createdAt' => new \DateTimeImmutable('2026-02-01 08:00:00+00:00'),
            'endedAt' => new \DateTimeImmutable('2026-02-01 09:00:00+00:00'),
        ]);
        $latest = InterventionFactory::createOne([
            'antenna' => $antenna,
            'createdAt' => new \DateTimeImmutable('2026-05-01 08:00:00+00:00'),
        ]);
        InterventionFactory::createOne([
            'antenna' => $antenna,
            'createdAt' => new \DateTimeImmutable('2026-03-01 08:00:00+00:00'),
            'endedAt' => new \DateTimeImmutable('2026-03-01 09:00:00+00:00'),
        ]);

        self::assertSame($latest->getId()->toRfc4122(), $this->getLastIntervention('')['id']);
    }

    public function testInterventionsCreatedInTheSameSecondAreSeparatedById(): void
    {
        $antenna = AntennaFactory::createOne();
        $sameSecond = new \DateTimeImmutable('2026-05-04 10:00:00+00:00');
        $older = new Intervention($antenna, 'Closed', 'Camille Martin', InterventionPriority::Low, $sameSecond);
        $older->close($sameSecond);
        $newer = new Intervention($antenna, 'Reopened', 'Alex Durand', InterventionPriority::High, $sameSecond);
        self::assertGreaterThan($older->getId()->toRfc4122(), $newer->getId()->toRfc4122());

        // Inserted newest first: without the id tie-breaker, the backward index scan would return the older one
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($newer);
        $entityManager->flush();
        $entityManager->persist($older);
        $entityManager->flush();

        self::assertSame($newer->getId()->toRfc4122(), $this->getLastIntervention('')['id']);
    }

    public function testListRunsInThreeQueriesWhateverThePageSize(): void
    {
        foreach (AntennaFactory::createMany(5) as $antenna) {
            InterventionFactory::createOne([
                'antenna' => $antenna,
                'createdAt' => new \DateTimeImmutable('2026-02-01 08:00:00+00:00'),
                'endedAt' => new \DateTimeImmutable('2026-02-01 09:00:00+00:00'),
            ]);
            InterventionFactory::createOne([
                'antenna' => $antenna,
                'createdAt' => new \DateTimeImmutable('2026-04-01 08:00:00+00:00'),
            ]);
        }
        // Nothing left in the identity map: any lazy loading would show up as an extra query
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        // The client has not rebooted its kernel yet: the collector still holds the inserts made above
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $debugDataHolder);
        $debugDataHolder->reset();

        $this->client->enableProfiler();
        $page = $this->getList('');

        self::assertIsArray($page['data']);
        self::assertCount(5, $page['data']);
        foreach ($page['data'] as $antenna) {
            self::assertIsArray($antenna);
            self::assertIsArray($antenna['last_intervention']);
        }
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        self::assertSame(3, $collector->getQueryCount());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidQueryProvider(): iterable
    {
        yield 'unknown status' => ['status=FOO', 'status'];
        yield 'lowercase status' => ['status=down', 'status'];
        yield 'empty status' => ['status=', 'status'];
        yield 'empty city' => ['city=', 'city'];
        yield 'city longer than the column' => ['city='.str_repeat('a', 101), 'city'];
        yield 'limit above the maximum' => ['limit=5000', 'limit'];
        yield 'zero limit' => ['limit=0', 'limit'];
        yield 'non-numeric limit' => ['limit=abc', 'limit'];
        yield 'zero page' => ['page=0', 'page'];
        yield 'page that would overflow the offset' => ['page='.(ListAntennasQuery::MAX_PAGE + 1), 'page'];
    }

    #[DataProvider('invalidQueryProvider')]
    public function testInvalidParameterIsRejected(string $queryString, string $propertyPath): void
    {
        $body = $this->getList('?'.$queryString);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('https://api.example/errors/validation-failed', $body['type']);
        self::assertIsArray($body['violations']);
        self::assertCount(1, $body['violations']);
        self::assertIsArray($body['violations'][0]);
        self::assertSame($propertyPath, $body['violations'][0]['propertyPath']);
        // No internal class name leaks into the error, whatever the cause
        self::assertStringNotContainsString('App\\', (string) $this->client->getResponse()->getContent());
    }

    public function testUnknownParameterIsIgnored(): void
    {
        AntennaFactory::createOne();
        $down = AntennaFactory::createOne();
        InterventionFactory::createOne(['antenna' => $down]);

        self::assertCount(2, $this->getIds('?stauts=DOWN'));
    }

    /**
     * @return array<mixed>
     */
    private function getList(string $queryString): array
    {
        $this->client->request('GET', '/api/antennas'.$queryString);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    /**
     * @return list<mixed>
     */
    private function getIds(string $queryString): array
    {
        $page = $this->getList($queryString);
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($page['data']);

        return array_column($page['data'], 'id');
    }

    /**
     * @return array<mixed>
     */
    private function getLastIntervention(string $queryString): array
    {
        $page = $this->getList($queryString);
        self::assertIsArray($page['data']);
        self::assertCount(1, $page['data']);
        self::assertIsArray($page['data'][0]);
        self::assertIsArray($page['data'][0]['last_intervention']);

        return $page['data'][0]['last_intervention'];
    }

    private static function id(Antenna $antenna): string
    {
        return $antenna->getId()->toRfc4122();
    }
}
