<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * Routing runs before the firewall: without the write routes, an HTTP request gets a 404 before any authentication.
 * The real access_control and firewall configuration is therefore checked directly.
 */
final class SecurityConfigurationTest extends KernelTestCase
{
    private const string INTERVENTION_URL = '/api/interventions/0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10';

    /**
     * @return iterable<string, array{string, string, list<string>|null}>
     */
    public static function accessProvider(): iterable
    {
        yield 'list of antennas' => ['GET', '/api/antennas', ['PUBLIC_ACCESS']];
        yield 'HEAD on the list' => ['HEAD', '/api/antennas', ['PUBLIC_ACCESS']];
        yield 'API documentation' => ['GET', '/api/doc', ['PUBLIC_ACCESS']];
        yield 'supervision page' => ['GET', '/', null];
        yield 'intervention creation' => ['POST', '/api/antennas/0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41/interventions', ['IS_AUTHENTICATED']];
        yield 'intervention closure' => ['PATCH', self::INTERVENTION_URL.'/close', ['IS_AUTHENTICATED']];
        // Denied unless explicitly allowed: a method listed nowhere is protected too
        yield 'unlisted DELETE' => ['DELETE', self::INTERVENTION_URL, ['IS_AUTHENTICATED']];
        yield 'unlisted PUT' => ['PUT', self::INTERVENTION_URL, ['IS_AUTHENTICATED']];
    }

    /**
     * @param list<string>|null $expectedAttributes
     */
    #[DataProvider('accessProvider')]
    public function testAccessControl(string $method, string $path, ?array $expectedAttributes): void
    {
        self::bootKernel();
        $accessMap = self::getContainer()->get('security.access_map');
        self::assertInstanceOf(AccessMapInterface::class, $accessMap);

        [$attributes] = $accessMap->getPatterns(Request::create($path, $method));

        self::assertSame($expectedAttributes, $attributes);
    }

    public function testApiFirewallIsStateless(): void
    {
        self::bootKernel();
        $firewallMap = self::getContainer()->get('security.firewall.map');
        self::assertInstanceOf(FirewallMap::class, $firewallMap);

        $config = $firewallMap->getFirewallConfig(Request::create(self::INTERVENTION_URL.'/close', 'PATCH'));

        self::assertNotNull($config);
        self::assertSame('api', $config->getName());
        self::assertTrue($config->isStateless());
    }
}
