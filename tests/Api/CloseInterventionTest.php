<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Antenna;
use App\Enum\InterventionPriority;
use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class CloseInterventionTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2026-10-09 08:30:00+00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(self::NOW);
    }

    public function testClosureReturnsTheInterventionAndSetsTheAntennaUp(): void
    {
        $antenna = AntennaFactory::createOne();
        $intervention = InterventionFactory::createOne([
            'antenna' => $antenna,
            'description' => 'Remplacement du module radio',
            'technicianIdentity' => 'Camille Martin',
            'priority' => InterventionPriority::High,
            'createdAt' => new \DateTimeImmutable('2026-10-08 14:00:00+00:00'),
        ]);
        $id = $intervention->getId()->toRfc4122();
        self::assertSame('DOWN', $this->antennaStatus($antenna));

        $body = $this->close($id);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame([
            'id' => $id,
            'description' => 'Remplacement du module radio',
            'technician_identity' => 'Camille Martin',
            'priority' => 'HIGH',
            'created_at' => '2026-10-08T14:00:00+00:00',
            'ended_at' => '2026-10-09T08:30:00+00:00',
        ], $body);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $this->endedAt($id));
        self::assertSame('UP', $this->antennaStatus($antenna));
    }

    public function testSecondClosureIsAConflictAndKeepsTheFirstEndDate(): void
    {
        $antenna = AntennaFactory::createOne();
        $id = InterventionFactory::createOne(['antenna' => $antenna])->getId()->toRfc4122();
        $this->close($id);
        self::assertResponseStatusCodeSame(200);
        // An hour later: a second closure that went through would move ended_at
        self::mockTime('2026-10-09 09:30:00+00:00');

        $body = $this->close($id);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame([
            'type' => 'https://api.example/errors/intervention-already-closed',
            'title' => 'Intervention already closed',
            'status' => 409,
            'detail' => \sprintf('Intervention %s is already closed.', $id),
        ], $body);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $this->endedAt($id));
        self::assertSame('UP', $this->antennaStatus($antenna));
    }

    public function testAntennaCanBeRepairedAgainAfterAClosure(): void
    {
        $antenna = AntennaFactory::createOne();
        $payload = json_encode(['description' => 'Panne', 'technician_identity' => 'Camille Martin', 'priority' => 'LOW'], \JSON_THROW_ON_ERROR);

        $first = $this->request('POST', self::interventionsUri($antenna), $payload);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($first['id']);
        $this->close($first['id']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('UP', $this->antennaStatus($antenna));
        $second = $this->request('POST', self::interventionsUri($antenna), $payload);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('DOWN', $this->antennaStatus($antenna));
        self::assertSame(
            [$second['id']],
            $this->connection()->fetchFirstColumn('SELECT id FROM intervention WHERE antenna_id = ? AND ended_at IS NULL', [self::id($antenna)]),
        );
        self::assertSame(2, $this->connection()->fetchOne('SELECT COUNT(*) FROM intervention WHERE antenna_id = ?', [self::id($antenna)]));
    }

    /**
     * @return array<mixed>
     */
    private function close(string $interventionId): array
    {
        return $this->request('PATCH', '/api/interventions/'.$interventionId.'/close');
    }

    /**
     * @return array<mixed>
     */
    private function request(string $method, string $uri, string $content = ''): array
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer dev-token-change-me'];
        if ('' !== $content) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $this->client->request($method, $uri, server: $server, content: $content);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function endedAt(string $interventionId): ?\DateTimeImmutable
    {
        $endedAt = $this->connection()->fetchOne('SELECT ended_at FROM intervention WHERE id = ?', [$interventionId]);
        self::assertTrue(null === $endedAt || \is_string($endedAt));

        return null === $endedAt ? null : new \DateTimeImmutable($endedAt);
    }

    // Read straight from the database: the identity map of the test could hide what was really written
    private function antennaStatus(Antenna $antenna): mixed
    {
        return $this->connection()->fetchOne('SELECT status FROM antenna WHERE id = ?', [self::id($antenna)]);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private static function interventionsUri(Antenna $antenna): string
    {
        return '/api/antennas/'.self::id($antenna).'/interventions';
    }

    private static function id(Antenna $antenna): string
    {
        return $antenna->getId()->toRfc4122();
    }
}
