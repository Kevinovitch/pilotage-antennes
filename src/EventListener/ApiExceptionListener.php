<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Exception\ActiveInterventionExistsException;
use App\Exception\InterventionAlreadyClosedException;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Renders every error under /api as RFC 9457 Problem Details.
 *
 * Priority -1: after the Security firewall (1) and the error logger (0), which must still see
 * the exception, and before Symfony's default error rendering (-128).
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -1)]
final readonly class ApiExceptionListener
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

    public function __invoke(ExceptionEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        if ('/api' !== $path && !str_starts_with($path, '/api/')) {
            return;
        }

        $exception = $event->getThrowable();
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

        $event->setResponse(new JsonResponse(
            $problem,
            $status,
            ['Content-Type' => 'application/problem+json'] + $flattened->getHeaders(),
        ));
    }
}
