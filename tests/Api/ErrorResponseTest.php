<?php

declare(strict_types=1);

namespace App\Tests\Api;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ErrorResponseTest extends WebTestCase
{
    public function testUnknownApiRouteReturnsProblemDetails(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/unknown');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame([
            'type' => 'https://api.example/errors/not-found',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'Not Found',
        ], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testIdentifierThatIsNotAUuidReturnsNotFound(): void
    {
        $client = self::createClient();
        $client->request('PATCH', '/api/interventions/not-a-uuid/close');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testErrorOutsideApiKeepsSymfonyDefaultRendering(): void
    {
        $client = self::createClient();
        $client->request('GET', '/unknown');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderNotSame('Content-Type', 'application/problem+json');
    }
}
