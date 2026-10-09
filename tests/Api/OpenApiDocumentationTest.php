<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\OpenApi\OpenApiResponseValidator;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class OpenApiDocumentationTest extends WebTestCase
{
    public function testSwaggerUiLoadsOnlyFilesServedByTheApplication(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/api/doc');

        self::assertResponseIsSuccessful();
        $urls = $crawler->filter('script[src], link[href], img[src]')->each(
            static fn ($node): string => (string) ($node->attr('src') ?? $node->attr('href')),
        );
        self::assertCount(6, $urls, 'Stylesheets, scripts and logo of Swagger UI');
        foreach ($urls as $url) {
            // Neither "https://cdn…" nor a protocol-relative "//cdn…"
            self::assertMatchesRegularExpression('#^/(?!/)#', $url);
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
    }

    public function testServedSpecificationIsTheVersionedOne(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc.json');

        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonFile(OpenApiResponseValidator::SPECIFICATION, (string) $client->getResponse()->getContent());
    }

    public function testSpecificationDescribesOnlyTheApiWithBearerAuthOnWrites(): void
    {
        $specification = json_decode((string) file_get_contents(OpenApiResponseValidator::SPECIFICATION), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($specification) && \is_array($specification['paths']));

        self::assertSame('3.1.0', $specification['openapi']);
        self::assertArrayNotHasKey('security', $specification, 'No global security: the list is public');
        $security = [];
        foreach ($specification['paths'] as $path => $operations) {
            \assert(\is_array($operations));
            foreach ($operations as $method => $operation) {
                \assert(\is_array($operation));
                $security[strtoupper($method).' '.$path] = $operation['security'] ?? null;
            }
        }
        self::assertSame([
            'GET /api/antennas' => null,
            'POST /api/antennas/{antennaId}/interventions' => [['bearerAuth' => []]],
            'PATCH /api/interventions/{id}/close' => [['bearerAuth' => []]],
        ], $security);
    }
}
