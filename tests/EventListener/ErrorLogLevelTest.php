<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Runs Symfony's error logger with the application's framework.exceptions mapping: client errors are
 * expected outcomes, server errors are incidents.
 */
final class ErrorLogLevelTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function exceptionProvider(): iterable
    {
        yield '400' => [new BadRequestHttpException(), LogLevel::INFO];
        yield '404' => [new NotFoundHttpException(), LogLevel::INFO];
        yield '405' => [new MethodNotAllowedHttpException(['GET']), LogLevel::INFO];
        yield '415' => [new UnsupportedMediaTypeHttpException(), LogLevel::INFO];
        yield '422' => [new UnprocessableEntityHttpException(), LogLevel::INFO];
        yield '500 as an HTTP exception' => [new HttpException(500), LogLevel::CRITICAL];
        yield '503 as an HTTP exception' => [new HttpException(503), LogLevel::CRITICAL];
        yield 'unexpected error' => [new \RuntimeException('Boom'), LogLevel::CRITICAL];
    }

    #[DataProvider('exceptionProvider')]
    public function testExceptionIsLoggedAtTheLevelOfItsStatus(\Throwable $exception, string $expectedLevel): void
    {
        $kernel = self::bootKernel();
        $listener = self::getContainer()->get('exception_listener');
        self::assertInstanceOf(ErrorListener::class, $listener);

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                \assert(\is_string($level));
                $this->levels[] = $level;
            }
        };
        // Only the output is replaced, to read the level without writing to stderr; the mapping is the real one
        new \ReflectionProperty(ErrorListener::class, 'logger')->setValue($listener, $logger);

        $listener->logKernelException(
            new ExceptionEvent($kernel, Request::create('/api/antennas'), HttpKernelInterface::MAIN_REQUEST, $exception),
        );

        self::assertSame([$expectedLevel], $logger->levels);
    }
}
