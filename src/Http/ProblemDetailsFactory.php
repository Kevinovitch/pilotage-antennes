<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ActiveInterventionExistsException;
use App\Exception\AntennaNotFoundException;
use App\Exception\InterventionAlreadyClosedException;
use App\Exception\InterventionNotFoundException;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Builds the RFC 9457 Problem Details response of an API error, the single place where its format is defined.
 */
final readonly class ProblemDetailsFactory
{
    private const string TYPE_PREFIX = 'https://api.example/errors/';

    // Business exceptions do not know HTTP: their status, slug and title are decided here
    private const array BUSINESS_ERRORS = [
        AntennaNotFoundException::class => [Response::HTTP_NOT_FOUND, 'antenna-not-found', 'Antenna not found'],
        InterventionNotFoundException::class => [Response::HTTP_NOT_FOUND, 'intervention-not-found', 'Intervention not found'],
        ActiveInterventionExistsException::class => [Response::HTTP_CONFLICT, 'active-intervention-exists', 'Active intervention already exists'],
        InterventionAlreadyClosedException::class => [Response::HTTP_CONFLICT, 'intervention-already-closed', 'Intervention already closed'],
    ];

    public function __construct(
        private NormalizerInterface $normalizer,
    ) {
    }

    public function create(\Throwable $exception): JsonResponse
    {
        $businessError = self::BUSINESS_ERRORS[$exception::class] ?? null;

        $flattened = FlattenException::createFromThrowable($exception, $businessError[0] ?? null);
        $status = $flattened->getStatusCode();
        $title = $businessError[2] ?? (Response::HTTP_UNPROCESSABLE_ENTITY === $status ? 'Validation Failed' : $flattened->getStatusText());
        $slug = $businessError[1] ?? strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));

        $problem = $this->normalizer->normalize($flattened, 'json', [
            'exception' => $exception,
            'title' => $title,
            // Same body in every environment: no class, trace or internal message, even with APP_DEBUG=1.
            // Debug details stay in the logs and the profiler.
            'debug' => false,
        ]);
        \assert(\is_array($problem));

        $problem['type'] = self::TYPE_PREFIX.$slug;
        if (isset($problem['violations']) && \is_array($problem['violations'])) {
            // template, parameters and type are Symfony internals; parameters.hint even names the PHP property
            $problem['violations'] = array_map(
                static function (mixed $violation): array {
                    \assert(\is_array($violation));

                    return ['propertyPath' => $violation['propertyPath'], 'title' => $violation['title']];
                },
                $problem['violations'],
            );
        }
        if (null !== $businessError) {
            $problem['detail'] = $exception->getMessage();
        }

        return new JsonResponse(
            $problem,
            $status,
            ['Content-Type' => 'application/problem+json'] + $flattened->getHeaders(),
        );
    }
}
