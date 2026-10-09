<?php

declare(strict_types=1);

namespace App\Tests\OpenApi;

use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test client that fails the test as soon as a response of a documented operation departs from docs/openapi.json.
 */
final class OpenApiValidatingBrowser extends KernelBrowser
{
    protected function doRequest(object $request): Response
    {
        $response = parent::doRequest($request);

        $errors = OpenApiResponseValidator::instance()->validate($request, $response);
        if (null !== $errors && [] !== $errors) {
            Assert::fail("Response does not match docs/openapi.json:\n".implode("\n", $errors));
        }

        return $response;
    }
}
