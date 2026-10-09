<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Antenna;
use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class CreateInterventionTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2026-10-09 08:30:00+00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(self::NOW);
    }

    public function testCreationReturnsTheInterventionAndSetsTheAntennaDown(): void
    {
        $antenna = AntennaFactory::createOne();

        $body = $this->create($antenna, [
            'description' => 'Remplacement du module radio',
            'technician_identity' => 'Camille Martin',
            'priority' => 'HIGH',
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertResponseNotHasHeader('Location');
        self::assertIsString($body['id']);
        self::assertSame([
            'id' => $body['id'],
            'description' => 'Remplacement du module radio',
            'technician_identity' => 'Camille Martin',
            'priority' => 'HIGH',
            'created_at' => '2026-10-09T08:30:00+00:00',
            'ended_at' => null,
        ], $body);

        $intervention = $this->connection()->fetchAssociative(
            'SELECT antenna_id, created_at, ended_at FROM intervention WHERE id = ?',
            [$body['id']],
        );
        self::assertIsArray($intervention);
        self::assertSame(self::id($antenna), $intervention['antenna_id']);
        self::assertIsString($intervention['created_at']);
        self::assertEquals(new \DateTimeImmutable(self::NOW), new \DateTimeImmutable($intervention['created_at']));
        self::assertNull($intervention['ended_at']);
        self::assertSame('DOWN', $this->antennaStatus($antenna));
    }

    public function testSecondActiveInterventionIsRejected(): void
    {
        $antenna = AntennaFactory::createOne();
        $active = InterventionFactory::createOne(['antenna' => $antenna]);

        $body = $this->create($antenna, [
            'description' => 'Second passage',
            'technician_identity' => 'Alex Durand',
            'priority' => 'LOW',
        ]);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame([
            'type' => 'https://api.example/errors/active-intervention-exists',
            'title' => 'Active intervention already exists',
            'status' => 409,
            'detail' => \sprintf('Antenna %s already has an active intervention (%s).', self::id($antenna), $active->getId()->toRfc4122()),
        ], $body);

        self::assertSame(
            [$active->getId()->toRfc4122()],
            $this->connection()->fetchFirstColumn('SELECT id FROM intervention WHERE antenna_id = ?', [self::id($antenna)]),
        );
        self::assertSame('DOWN', $this->antennaStatus($antenna));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function create(Antenna $antenna, array $payload): array
    {
        $this->client->request(
            'POST',
            '/api/antennas/'.self::id($antenna).'/interventions',
            server: ['HTTP_AUTHORIZATION' => 'Bearer dev-token-change-me', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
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

    private static function id(Antenna $antenna): string
    {
        return $antenna->getId()->toRfc4122();
    }
}
