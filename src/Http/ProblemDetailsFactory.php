<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ActiveInterventionExistsException;
use App\Exception\InterventionAlreadyClosedException;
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
    private const array CONFLICTS = [
        ActiveInterventionExistsException::class => ['active-intervention-exists', 'Active intervention already exists'],
        InterventionAlreadyClosedException::class => ['intervention-already-closed', 'Intervention already closed'],
    ];

    public function __construct(
        private NormalizerInterface $normalizer,
    ) {
    }

    public function create(\Throwable $exception): JsonResponse
    {
        $conflict = self::CONFLICTS[$exception::class] ?? null;

        $flattened = FlattenException::createFromThrowable($exception, null === $conflict ? null : Response::HTTP_CONFLICT);
        $status = $flattened->getStatusCode();
        $title = $conflict[1] ?? (Response::HTTP_UNPROCESSABLE_ENTITY === $status ? 'Validation Failed' : $flattened->getStatusText());
        $slug = $conflict[0] ?? strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));

        $problem = $this->normalizer->normalize($flattened, 'json', [
            'exception' => $exception,
            'title' => $title,
            // Same body in every environment: no class, trace or internal message, even with APP_DEBUG=1.
            // Debug details stay in the logs and the profiler.
            'debug' => false,
        ]);
        \assert(\is_array($problem));

        $problem['type'] = self::TYPE_PREFIX.$slug;
        if (null !== $conflict) {
            $problem['detail'] = $exception->getMessage();
        }

        return new JsonResponse(
            $problem,
            $status,
            ['Content-Type' => 'application/problem+json'] + $flattened->getHeaders(),
        );
    }
}
