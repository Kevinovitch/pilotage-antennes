<?php

declare(strict_types=1);

namespace App\Security;

use App\Http\ProblemDetailsFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Builds the 401 of the API firewall: these responses never reach ApiExceptionListener,
 * so they go through the same ProblemDetailsFactory. Only the RFC 6750 challenge differs.
 */
final readonly class UnauthorizedResponder implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
    public function __construct(
        private ProblemDetailsFactory $problemDetailsFactory,
    ) {
    }

    /**
     * No token, or a malformed Authorization header.
     */
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->problemDetailsFactory->create(new UnauthorizedHttpException('Bearer'));
    }

    /**
     * A token that matches none of API_TOKENS.
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->problemDetailsFactory->create(new UnauthorizedHttpException('Bearer error="invalid_token"'));
    }
}
