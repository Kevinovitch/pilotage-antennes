<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Antenna;
use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\Uid\Uuid;

final class CreateInterventionTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2026-10-09 08:30:00+00:00';

    private const array VALID_PAYLOAD = [
        'description' => 'Remplacement du module radio',
        'technician_identity' => 'Camille Martin',
        'priority' => 'HIGH',
    ];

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
     * @return iterable<string, array{string, list<string>}>
     */
    public static function invalidPayloadProvider(): iterable
    {
        yield 'empty description' => ['{"description": "", "technician_identity": "Camille Martin", "priority": "HIGH"}', ['description']];
        yield 'description made of spaces' => ['{"description": "   ", "technician_identity": "Camille Martin", "priority": "HIGH"}', ['description']];
        yield 'empty technician_identity' => ['{"description": "Panne", "technician_identity": "", "priority": "HIGH"}', ['technician_identity']];
        yield 'technician_identity of 256 characters' => ['{"description": "Panne", "technician_identity": "'.str_repeat('a', 256).'", "priority": "HIGH"}', ['technician_identity']];
        yield 'priority outside the enum' => ['{"description": "Panne", "technician_identity": "Camille Martin", "priority": "URGENT"}', ['priority']];
        yield 'lowercase priority' => ['{"description": "Panne", "technician_identity": "Camille Martin", "priority": "high"}', ['priority']];
        yield 'description of the wrong type' => ['{"description": 123, "technician_identity": "Camille Martin", "priority": "HIGH"}', ['description']];
        yield 'null description' => ['{"description": null, "technician_identity": "Camille Martin", "priority": "HIGH"}', ['description']];
        yield 'missing priority' => ['{"description": "Panne", "technician_identity": "Camille Martin"}', ['priority']];
        yield 'empty object' => ['{}', ['description', 'technician_identity', 'priority']];
        yield 'JSON array' => ['[]', ['description', 'technician_identity', 'priority']];
    }

    /**
     * @param list<string> $propertyPaths
     */
    #[DataProvider('invalidPayloadProvider')]
    public function testInvalidPayloadIsRejected(string $content, array $propertyPaths): void
    {
        $antenna = AntennaFactory::createOne();

        $body = $this->post(self::uri($antenna), $content);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame('https://api.example/errors/validation-failed', $body['type']);
        self::assertIsArray($body['violations']);
        // Snake_case paths: the names of the API, not those of the PHP properties
        self::assertSame($propertyPaths, array_column($body['violations'], 'propertyPath'));
        self::assertStringNotContainsString('App\\', (string) $this->client->getResponse()->getContent());
        $this->assertNothingWritten($antenna);
    }

    public function testMissingFieldDoesNotExposeThePhpPropertyName(): void
    {
        $antenna = AntennaFactory::createOne();

        $body = $this->post(self::uri($antenna), '{"description": "Panne", "priority": "HIGH"}');

        self::assertResponseStatusCodeSame(422);
        self::assertSame([
            ['propertyPath' => 'technician_identity', 'title' => 'This value should be of type string.'],
        ], $body['violations']);
        self::assertStringNotContainsString('technicianIdentity', (string) $this->client->getResponse()->getContent());
    }

    public function testTechnicianIdentityOf255CharactersIsAccepted(): void
    {
        $body = $this->create(AntennaFactory::createOne(), ['technician_identity' => str_repeat('a', 255)] + self::VALID_PAYLOAD);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(str_repeat('a', 255), $body['technician_identity']);
    }

    public function testMalformedJsonIsABadRequest(): void
    {
        $antenna = AntennaFactory::createOne();

        self::assertSame(self::problem(400, 'bad-request', 'Bad Request'), $this->post(self::uri($antenna), '{"description": '));
        $this->assertNothingWritten($antenna);
    }

    public function testEmptyBodyIsABadRequest(): void
    {
        $antenna = AntennaFactory::createOne();

        self::assertSame(self::problem(400, 'bad-request', 'Bad Request'), $this->post(self::uri($antenna), ''));
        $this->assertNothingWritten($antenna);
    }

    public function testEmptyBodyWithoutContentTypeIsABadRequestNotAnUnsupportedMediaType(): void
    {
        $antenna = AntennaFactory::createOne();

        // The emptiness of the body is checked before its format
        self::assertSame(self::problem(400, 'bad-request', 'Bad Request'), $this->post(self::uri($antenna), '', null));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function nonJsonContentTypeProvider(): iterable
    {
        yield 'plain text' => ['text/plain'];
        yield 'HTML form' => ['application/x-www-form-urlencoded'];
        yield 'no Content-Type' => [null];
    }

    #[DataProvider('nonJsonContentTypeProvider')]
    public function testNonJsonBodyIsAnUnsupportedMediaType(?string $contentType): void
    {
        $antenna = AntennaFactory::createOne();

        $body = $this->post(self::uri($antenna), json_encode(self::VALID_PAYLOAD, \JSON_THROW_ON_ERROR), $contentType);

        self::assertSame(self::problem(415, 'unsupported-media-type', 'Unsupported Media Type'), $body);
        $this->assertNothingWritten($antenna);
    }

    public function testUnknownAntennaIsNotFound(): void
    {
        $unknownId = Uuid::v7()->toRfc4122();

        $body = $this->post('/api/antennas/'.$unknownId.'/interventions', json_encode(self::VALID_PAYLOAD, \JSON_THROW_ON_ERROR));

        self::assertSame([
            'type' => 'https://api.example/errors/antenna-not-found',
            'title' => 'Antenna not found',
            'status' => 404,
            'detail' => \sprintf('Antenna %s not found.', $unknownId),
        ], $body);
    }

    public function testIdentifierThatIsNotAUuidIsRejectedByRoutingBeforeAuthenticationAndAnyQuery(): void
    {
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $debugDataHolder);
        $debugDataHolder->reset();
        $this->client->enableProfiler();

        // Without a token: the route requirement rejects the URL before the firewall, so a 404 rather than a 401
        $this->client->request('POST', '/api/antennas/not-a-uuid/interventions', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        // The generic 404 of the routing, not the business antenna-not-found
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

    public function testIndexViolationIsAConflictAndTheNextRequestStillWorks(): void
    {
        $antenna = AntennaFactory::createOne();
        $otherAntenna = AntennaFactory::createOne();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        // Emulates a concurrent write that bypassed the lock: an active intervention appears after the check,
        // just before the insert, so that the real partial unique index of PostgreSQL raises the violation
        $entityManager->getEventManager()->addEventListener(Events::preFlush, new class(self::id($antenna), self::NOW) {
            private bool $done = false;

            public function __construct(private readonly string $antennaId, private readonly string $createdAt)
            {
            }

            public function preFlush(PreFlushEventArgs $args): void
            {
                if ($this->done) {
                    return;
                }
                $this->done = true;
                $args->getObjectManager()->getConnection()->insert('intervention', [
                    'id' => Uuid::v7()->toRfc4122(),
                    'antenna_id' => $this->antennaId,
                    'description' => 'Concurrent write',
                    'technician_identity' => 'Script',
                    'priority' => 'LOW',
                    'created_at' => $this->createdAt,
                ]);
            }
        });
        // Same kernel for both requests: services are reset between them, as in the FrankenPHP worker loop
        $this->client->disableReboot();

        $body = $this->create($antenna, self::VALID_PAYLOAD);

        self::assertSame(self::problem(409, 'active-intervention-exists', 'Active intervention already exists', \sprintf('Antenna %s already has an active intervention.', self::id($antenna))), $body);
        self::assertFalse($entityManager->isOpen());
        // Rolled back as a whole: neither the concurrent row nor ours, and the antenna is still UP
        $this->assertNothingWritten($antenna);

        $this->create($otherAntenna, self::VALID_PAYLOAD);

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($entityManager->isOpen());
        self::assertSame('DOWN', $this->antennaStatus($otherAntenna));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function create(Antenna $antenna, array $payload): array
    {
        return $this->post(self::uri($antenna), json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<mixed>
     */
    private function post(string $uri, string $content, ?string $contentType = 'application/json'): array
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer dev-token-change-me'];
        if (null !== $contentType) {
            $server['CONTENT_TYPE'] = $contentType;
        }
        $this->client->request('POST', $uri, server: $server, content: $content);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function assertNothingWritten(Antenna $antenna): void
    {
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM intervention WHERE antenna_id = ?', [self::id($antenna)]));
        self::assertSame('UP', $this->antennaStatus($antenna));
    }

    /**
     * @return array{type: string, title: string, status: int, detail: string}
     */
    private static function problem(int $status, string $slug, string $title, ?string $detail = null): array
    {
        return ['type' => 'https://api.example/errors/'.$slug, 'title' => $title, 'status' => $status, 'detail' => $detail ?? $title];
    }

    private static function uri(Antenna $antenna): string
    {
        return '/api/antennas/'.self::id($antenna).'/interventions';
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
