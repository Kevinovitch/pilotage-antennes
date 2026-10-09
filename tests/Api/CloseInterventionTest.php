<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Antenna;
use App\Enum\InterventionPriority;
use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\Uid\Uuid;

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

    public function testUnknownInterventionIsNotFound(): void
    {
        $unknownId = Uuid::v7()->toRfc4122();

        self::assertSame(self::problem(404, 'intervention-not-found', 'Intervention not found', \sprintf('Intervention %s not found.', $unknownId)), $this->close($unknownId));
    }

    public function testIdentifierThatIsNotAUuidIsRejectedByRoutingBeforeAuthenticationAndAnyQuery(): void
    {
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $debugDataHolder);
        $debugDataHolder->reset();
        $this->client->enableProfiler();

        // Without a token: the route requirement rejects the URL before the firewall, so a 404 rather than a 401
        $this->client->request('PATCH', '/api/interventions/not-a-uuid/close');

        // The generic 404 of the routing, not the business intervention-not-found
        self::assertSame(
            self::problem(404, 'not-found', 'Not Found'),
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        self::assertSame(0, $collector->getQueryCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodyProvider(): iterable
    {
        yield 'ended_at chosen by the client' => ['{"ended_at": "2026-10-01T00:00:00+00:00"}'];
        yield 'empty JSON object' => ['{}'];
        yield 'spaces only' => ['   '];
    }

    #[DataProvider('bodyProvider')]
    public function testAnyBodyIsABadRequest(string $content): void
    {
        $antenna = AntennaFactory::createOne();
        $id = InterventionFactory::createOne(['antenna' => $antenna])->getId()->toRfc4122();

        self::assertSame(self::problem(400, 'bad-request', 'Bad Request'), $this->request('PATCH', '/api/interventions/'.$id.'/close', $content));
        $this->assertStillActive($id, $antenna);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function unauthorizedProvider(): iterable
    {
        yield 'no token' => [[], 'Bearer'];
        yield 'unknown token' => [['HTTP_AUTHORIZATION' => 'Bearer wrong-token'], 'Bearer error="invalid_token"'];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('unauthorizedProvider')]
    public function testClosureWithoutAValidTokenIsUnauthorized(array $server, string $wwwAuthenticate): void
    {
        $antenna = AntennaFactory::createOne();
        $id = InterventionFactory::createOne(['antenna' => $antenna])->getId()->toRfc4122();

        $this->client->request('PATCH', '/api/interventions/'.$id.'/close', server: $server);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', $wwwAuthenticate);
        self::assertSame(
            self::problem(401, 'unauthorized', 'Unauthorized'),
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
        $this->assertStillActive($id, $antenna);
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

    private function assertStillActive(string $interventionId, Antenna $antenna): void
    {
        self::assertNull($this->endedAt($interventionId));
        self::assertSame('DOWN', $this->antennaStatus($antenna));
    }

    /**
     * @return array{type: string, title: string, status: int, detail: string}
     */
    private static function problem(int $status, string $slug, string $title, ?string $detail = null): array
    {
        return ['type' => 'https://api.example/errors/'.$slug, 'title' => $title, 'status' => $status, 'detail' => $detail ?? $title];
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
