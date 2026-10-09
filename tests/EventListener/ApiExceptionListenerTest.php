<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\EventListener\ApiExceptionListener;
use App\Exception\ActiveInterventionExistsException;
use App\Exception\InterventionAlreadyClosedException;
use App\Exception\InterventionNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Runs with the default test configuration (APP_DEBUG=1): the body must not depend on debug mode.
 */
final class ApiExceptionListenerTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{\Throwable, int, string, string, string}>
     */
    public static function exceptionProvider(): iterable
    {
        yield 'malformed JSON' => [
            // Thrown this way by #[MapRequestPayload]
            new BadRequestHttpException('Request payload contains invalid "json" data.', new NotEncodableValueException('Syntax error')),
            400, 'bad-request', 'Bad Request', 'Bad Request',
        ];
        yield 'not found' => [
            new NotFoundHttpException('"App\Entity\Antenna" object not found by "EntityValueResolver".'),
            404, 'not-found', 'Not Found', 'Not Found',
        ];
        yield 'method not allowed' => [
            new MethodNotAllowedHttpException(['GET'], 'No route found: Method Not Allowed (Allow: GET)'),
            405, 'method-not-allowed', 'Method Not Allowed', 'Method Not Allowed',
        ];
        yield 'active intervention exists' => [
            new ActiveInterventionExistsException(
                Uuid::fromString('0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41'),
                Uuid::fromString('0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10'),
            ),
            409, 'active-intervention-exists', 'Active intervention already exists',
            'Antenna 0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41 already has an active intervention (0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10).',
        ];
        yield 'intervention already closed' => [
            new InterventionAlreadyClosedException(Uuid::fromString('0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10')),
            409, 'intervention-already-closed', 'Intervention already closed',
            'Intervention 0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10 is already closed.',
        ];
        yield 'intervention not found' => [
            new InterventionNotFoundException(Uuid::fromString('0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10')),
            404, 'intervention-not-found', 'Intervention not found',
            'Intervention 0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10 not found.',
        ];
        yield 'unexpected error' => [
            new \RuntimeException('SQLSTATE[08006] password authentication failed for user "app"'),
            500, 'internal-server-error', 'Internal Server Error', 'Internal Server Error',
        ];
    }

    #[DataProvider('exceptionProvider')]
    public function testExceptionIsRenderedAsProblemDetails(\Throwable $exception, int $status, string $slug, string $title, string $detail): void
    {
        $response = $this->handle($exception);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        // Exactly the four fields: no class, no trace, no internal message
        self::assertSame([
            'type' => 'https://api.example/errors/'.$slug,
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
        ], $this->decode($response));
    }

    public function testMethodNotAllowedKeepsTheAllowHeader(): void
    {
        $response = $this->handle(new MethodNotAllowedHttpException(['GET', 'HEAD']));

        self::assertSame('GET, HEAD', $response->headers->get('Allow'));
    }

    public function testValidationErrorListsViolationsFromThePreviousException(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, 'description', ''),
            new ConstraintViolation('The value you selected is not a valid choice.', null, [], null, 'priority', 'URGENT'),
        ]);
        // Thrown this way by #[MapRequestPayload]
        $exception = new HttpException(422, 'Validation failed', new ValidationFailedException(null, $violations));

        $response = $this->handle($exception);
        $problem = $this->decode($response);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('https://api.example/errors/validation-failed', $problem['type']);
        self::assertSame('Validation Failed', $problem['title']);
        self::assertSame(422, $problem['status']);
        self::assertSame("description: This value should not be blank.\npriority: The value you selected is not a valid choice.", $problem['detail']);
        self::assertIsArray($problem['violations']);
        self::assertSame(
            [
                ['description', 'This value should not be blank.'],
                ['priority', 'The value you selected is not a valid choice.'],
            ],
            array_map(
                static fn (mixed $violation): array => \is_array($violation) ? [$violation['propertyPath'], $violation['title']] : [],
                $problem['violations'],
            ),
        );
        self::assertArrayNotHasKey('trace', $problem);
    }

    public function testTypeErrorListsViolationsFromThePreviousException(): void
    {
        // Thrown this way by #[MapRequestPayload] when a value cannot be denormalized
        $exception = new HttpException(422, 'Type error', new PartialDenormalizationException(null, [
            NotNormalizableValueException::createForUnexpectedDataType('Internal denormalizer message', 'URGENT', ['int'], 'priority'),
        ]));

        $response = $this->handle($exception);
        $problem = $this->decode($response);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('https://api.example/errors/validation-failed', $problem['type']);
        self::assertSame('Validation Failed', $problem['title']);
        self::assertSame('priority: This value should be of type int.', $problem['detail']);
        self::assertIsArray($problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame('priority', $problem['violations'][0]['propertyPath']);
        self::assertSame('This value should be of type int.', $problem['violations'][0]['title']);
        self::assertStringNotContainsString('Internal denormalizer message', (string) $response->getContent());
    }

    public function testErrorOutsideApiIsLeftToSymfony(): void
    {
        $event = $this->dispatch('/', new \RuntimeException('Boom'));

        self::assertNull($event->getResponse());
    }

    private function handle(\Throwable $exception): Response
    {
        $response = $this->dispatch('/api/antennas', $exception)->getResponse();
        self::assertNotNull($response);

        return $response;
    }

    private function dispatch(string $path, \Throwable $exception): ExceptionEvent
    {
        $kernel = self::bootKernel();
        self::assertTrue($kernel->isDebug());

        $event = new ExceptionEvent($kernel, Request::create($path), HttpKernelInterface::MAIN_REQUEST, $exception);
        self::getContainer()->get(ApiExceptionListener::class)($event);

        return $event;
    }

    /**
     * @return array<mixed>
     */
    private function decode(Response $response): array
    {
        $problem = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);

        return $problem;
    }
}
