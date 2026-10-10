<?php

declare(strict_types=1);

namespace App\Tests\Dashboard;

use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class DashboardPageTest extends WebTestCase
{
    public function testPageCarriesOnlyTheStructureAndTheApiUrls(): void
    {
        $client = self::createClient();
        $antenna = AntennaFactory::createOne(['name' => 'LYO-PART-0042', 'city' => 'Villeurbanne']);
        InterventionFactory::createOne(['antenna' => $antenna, 'description' => 'Remplacement du module radio']);

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $dashboard = $crawler->filter('#dashboard');
        self::assertSame('/api/antennas', $dashboard->attr('data-antennas-url'));
        self::assertSame('/api/interventions/00000000-0000-4000-8000-000000000000/close', $dashboard->attr('data-close-url'));
        self::assertSame('00000000-0000-4000-8000-000000000000', $dashboard->attr('data-id-placeholder'));
        self::assertCount(0, $crawler->filter('#antennas > *'));

        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('LYO-PART-0042', $html);
        self::assertStringNotContainsString('Villeurbanne', $html);
        self::assertStringNotContainsString('Remplacement du module radio', $html);
        self::assertStringNotContainsString($antenna->getId()->toRfc4122(), $html);
    }

    public function testFiltersMatchWhatTheApiAcceptsAndPaginationStartsDisabled(): void
    {
        $crawler = self::createClient()->request('GET', '/');

        self::assertSame('100', $crawler->filter('#filters input[name="city"]')->attr('maxlength'));
        self::assertSame(
            ['', 'UP', 'DOWN'],
            $crawler->filter('#filters select[name="status"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')),
        );
        // Enabled by the JavaScript only once total_pages is known
        self::assertNotNull($crawler->filter('#previous-page')->attr('disabled'));
        self::assertNotNull($crawler->filter('#next-page')->attr('disabled'));
    }

    public function testPageContainsNoApiToken(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        $tokens = $_SERVER['API_TOKENS'] ?? '';
        self::assertIsString($tokens);
        $tokens = array_filter(array_map(trim(...), explode(',', $tokens)));
        self::assertNotEmpty($tokens);

        $html = (string) $client->getResponse()->getContent();
        foreach ($tokens as $token) {
            self::assertStringNotContainsString($token, $html);
        }
    }

    public function testEveryAssetIsServedByAssetMapperWithoutCdn(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/');

        self::assertCount(1, $crawler->filter('link[rel="stylesheet"][href^="/assets/vendor/bootstrap/"]'));
        // Neither a CDN nor the es-module-shims polyfill that importmap() would load from ga.jspm.io
        self::assertStringNotContainsString('https://', (string) $client->getResponse()->getContent());
    }
}
