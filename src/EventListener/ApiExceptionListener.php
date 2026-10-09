<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Http\ProblemDetailsFactory;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Renders every error under /api as RFC 9457 Problem Details.
 *
 * Priority -1: after the Security firewall (1) and the error logger (0), which must still see
 * the exception, and before Symfony's default error rendering (-128).
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -1)]
final readonly class ApiExceptionListener
{
    public function __construct(
        private ProblemDetailsFactory $problemDetailsFactory,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        if ('/api' !== $path && !str_starts_with($path, '/api/')) {
            return;
        }

        $event->setResponse($this->problemDetailsFactory->create($event->getThrowable()));
    }
}
