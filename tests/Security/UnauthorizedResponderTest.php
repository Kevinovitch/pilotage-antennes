<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\UnauthorizedResponder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class UnauthorizedResponderTest extends KernelTestCase
{
    private const array EXPECTED_BODY = [
        'type' => 'https://api.example/errors/unauthorized',
        'title' => 'Unauthorized',
        'status' => 401,
        'detail' => 'Unauthorized',
    ];

    public function testMissingTokenGetsAPlainBearerChallenge(): void
    {
        $response = $this->responder()->start($this->request());

        $this->assertUnauthorizedProblem($response);
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
    }

    public function testInvalidTokenGetsAnInvalidTokenChallenge(): void
    {
        $response = $this->responder()->onAuthenticationFailure($this->request(), new BadCredentialsException('Invalid API token.'));

        $this->assertUnauthorizedProblem($response);
        self::assertSame('Bearer error="invalid_token"', $response->headers->get('WWW-Authenticate'));
    }

    public function testBothCasesShareExactlyTheSameBody(): void
    {
        $request = $this->request();

        self::assertSame(
            $this->responder()->start($request)->getContent(),
            $this->responder()->onAuthenticationFailure($request, new BadCredentialsException('Invalid API token.'))->getContent(),
        );
    }

    private function assertUnauthorizedProblem(Response $response): void
    {
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(self::EXPECTED_BODY, json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('leaked-secret-token', (string) $response->getContent());
    }

    private function request(): Request
    {
        return Request::create('/api/interventions/0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10/close', 'PATCH', server: [
            'HTTP_AUTHORIZATION' => 'Bearer leaked-secret-token',
        ]);
    }

    private function responder(): UnauthorizedResponder
    {
        // Runs with the default test configuration (APP_DEBUG=1): the body must not depend on debug mode
        self::assertTrue(self::bootKernel()->isDebug());

        return self::getContainer()->get(UnauthorizedResponder::class);
    }
}
