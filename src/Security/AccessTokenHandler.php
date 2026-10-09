<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class AccessTokenHandler implements AccessTokenHandlerInterface
{
    /** @var list<string> */
    private array $tokens;

    public function __construct(
        #[Autowire(env: 'API_TOKENS')]
        #[\SensitiveParameter]
        string $tokens,
    ) {
        // Empty entries (empty variable, extra comma, spaces only) are dropped: an empty token is never valid
        $this->tokens = array_values(array_filter(
            array_map(trim(...), explode(',', $tokens)),
            static fn (string $token): bool => '' !== $token,
        ));
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        foreach ($this->tokens as $token) {
            if (hash_equals($token, $accessToken)) {
                return new UserBadge('api-client');
            }
        }

        // Never include the token: this message reaches the logs
        throw new BadCredentialsException('Invalid API token.');
    }
}
