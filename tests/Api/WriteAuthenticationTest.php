<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Factory\AntennaFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * End-to-end checks of the Bearer authentication, on the intervention creation route.
 */
final class WriteAuthenticationTest extends WebTestCase
{
    private const string PAYLOAD = '{"description": "Panne", "technician_identity": "Camille Martin", "priority": "HIGH"}';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function rejectedAuthorizationProvider(): iterable
    {
        yield 'no token' => [null, 'Bearer'];
        yield 'empty Bearer token' => ['Bearer ', 'Bearer'];
        yield 'Basic scheme' => ['Basic YWxhZGRpbjpvcGVuc2VzYW1l', 'Bearer'];
        yield 'unknown token' => ['Bearer wrong-token', 'Bearer error="invalid_token"'];
    }

    #[DataProvider('rejectedAuthorizationProvider')]
    public function testWriteWithoutAValidTokenIsUnauthorized(?string $authorization, string $wwwAuthenticate): void
    {
        $antennaId = AntennaFactory::createOne()->getId()->toRfc4122();

        $this->post($antennaId, $authorization);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('WWW-Authenticate', $wwwAuthenticate);
        self::assertSame([
            'type' => 'https://api.example/errors/unauthorized',
            'title' => 'Unauthorized',
            'status' => 401,
            'detail' => 'Unauthorized',
        ], json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
        $this->assertStatelessAndSilent($authorization);
    }

    public function testValidTokenReachesTheController(): void
    {
        $antennaId = AntennaFactory::createOne()->getId()->toRfc4122();

        $this->post($antennaId, 'Bearer dev-token-change-me');

        self::assertResponseStatusCodeSame(201);
        $this->assertStatelessAndSilent('Bearer dev-token-change-me');
    }

    private function post(string $antennaId, ?string $authorization): void
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $authorization) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        $this->client->request('POST', '/api/antennas/'.$antennaId.'/interventions', server: $server, content: self::PAYLOAD);
    }

    private function assertStatelessAndSilent(?string $authorization): void
    {
        $response = $this->client->getResponse();
        // Stateless firewall: no session, hence no cookie
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertSame([], $response->headers->getCookies());

        $token = trim(preg_replace('/^\S+/', '', $authorization ?? '') ?? '');
        if ('' !== $token) {
            self::assertStringNotContainsString($token, (string) $response->getContent());
            self::assertStringNotContainsString($token, (string) $response->headers);
        }
    }
}
