<?php

declare(strict_types=1);

namespace App\Tests\OpenApi;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class OpenApiResponseValidatorTest extends TestCase
{
    private const string CREATE_URI = '/api/antennas/0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41/interventions';

    private const array INTERVENTION = [
        'id' => '0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10',
        'description' => 'Remplacement du module radio',
        'technician_identity' => 'Camille Martin',
        'priority' => 'HIGH',
        'created_at' => '2026-10-07T09:30:00+00:00',
        'ended_at' => null,
    ];

    private const array UNAUTHORIZED = [
        'type' => 'https://api.example/errors/unauthorized',
        'title' => 'Unauthorized',
        'status' => 401,
        'detail' => 'Unauthorized',
    ];

    public function testMatchingResponseIsAccepted(): void
    {
        self::assertSame([], $this->validate('POST', self::CREATE_URI, new JsonResponse(self::INTERVENTION, 201)));
    }

    public function testAdditionalPropertyIsRejected(): void
    {
        $errors = $this->validate('POST', self::CREATE_URI, new JsonResponse(self::INTERVENTION + ['trace' => []], 201));

        self::assertNotSame([], $errors);
        self::assertStringContainsString('trace', implode("\n", $errors ?? []));
    }

    public function testInvalidEnumValueIsRejected(): void
    {
        self::assertNotSame([], $this->validate('POST', self::CREATE_URI, new JsonResponse(['priority' => 'URGENT'] + self::INTERVENTION, 201)));
    }

    public function testUndocumentedStatusIsRejected(): void
    {
        self::assertSame(
            ['POST /api/antennas/{antennaId}/interventions → 418: status not documented'],
            $this->validate('POST', self::CREATE_URI, new JsonResponse(self::INTERVENTION, 418)),
        );
    }

    public function testUndocumentedMediaTypeIsRejected(): void
    {
        // A Problem Details body sent as application/json
        self::assertSame(
            ['POST /api/antennas/{antennaId}/interventions → 401: media type "application/json" not documented'],
            $this->validate('POST', self::CREATE_URI, new JsonResponse(self::UNAUTHORIZED, 401, ['WWW-Authenticate' => 'Bearer'])),
        );
    }

    public function testMissingRequiredHeaderIsRejected(): void
    {
        self::assertSame(
            ['POST /api/antennas/{antennaId}/interventions → 401: missing required header WWW-Authenticate'],
            $this->validate('POST', self::CREATE_URI, new JsonResponse(self::UNAUTHORIZED, 401, ['Content-Type' => 'application/problem+json'])),
        );
    }

    public function testRequestOutsideTheDocumentedOperationsIsNotValidated(): void
    {
        self::assertNull($this->validate('GET', '/api/unknown', new JsonResponse([], 404)));
        self::assertNull($this->validate('DELETE', '/api/antennas', new JsonResponse([], 405)));
    }

    public function testEveryExampleMatchesItsSchema(): void
    {
        self::assertSame([], OpenApiResponseValidator::instance()->validateExamples());
    }

    /**
     * @return list<string>|null
     */
    private function validate(string $method, string $uri, JsonResponse $response): ?array
    {
        return OpenApiResponseValidator::instance()->validate(Request::create($uri, $method), $response);
    }
}
