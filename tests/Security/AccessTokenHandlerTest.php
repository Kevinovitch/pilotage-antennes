<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\AccessTokenHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class AccessTokenHandlerTest extends TestCase
{
    public function testValidTokenIsAcceptedDespiteSpacesInTheList(): void
    {
        $handler = new AccessTokenHandler(' first-token , second-token ');

        self::assertSame('api-client', $handler->getUserBadgeFrom('first-token')->getUserIdentifier());
        self::assertSame('api-client', $handler->getUserBadgeFrom('second-token')->getUserIdentifier());
    }

    public function testUnknownTokenIsRejected(): void
    {
        $this->expectException(BadCredentialsException::class);

        (new AccessTokenHandler('first-token,second-token'))->getUserBadgeFrom('first');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function emptyTokenProvider(): iterable
    {
        foreach (['empty variable' => '', 'single comma' => ',', 'spaces and commas' => ' , , ', 'extra comma' => 'token-a,,token-b', 'trailing comma' => 'token-a,'] as $case => $tokens) {
            yield $case.', empty token' => [$tokens, ''];
            yield $case.', spaces token' => [$tokens, ' '];
        }
    }

    #[DataProvider('emptyTokenProvider')]
    public function testMalformedTokenListNeverAcceptsAnEmptyToken(string $tokens, string $accessToken): void
    {
        $this->expectException(BadCredentialsException::class);

        (new AccessTokenHandler($tokens))->getUserBadgeFrom($accessToken);
    }

    public function testRejectedTokenAppearsNeitherInTheMessageNorInTheTrace(): void
    {
        // With zend.exception_ignore_args enabled, traces never hold arguments and this test would prove nothing
        self::assertFalse(filter_var(\ini_get('zend.exception_ignore_args'), \FILTER_VALIDATE_BOOLEAN));

        try {
            (new AccessTokenHandler('valid-token'))->getUserBadgeFrom('leaked-secret-token');
            self::fail('The token should have been rejected.');
        } catch (BadCredentialsException $exception) {
            self::assertStringNotContainsString('leaked-secret-token', $exception->getMessage());
            self::assertStringNotContainsString('leaked-secret-token', print_r($exception->getTrace(), true));
            self::assertStringNotContainsString('valid-token', print_r($exception->getTrace(), true));
        }
    }
}
