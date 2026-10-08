<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SmokeTest extends WebTestCase
{
    public function testApplicationBootsOnTheMigratedTestDatabase(): void
    {
        $client = self::createClient();
        self::assertSame('test', $client->getKernel()->getEnvironment());

        $connection = self::getContainer()->get(Connection::class);

        $databaseName = $connection->fetchOne('SELECT current_database()');
        self::assertIsString($databaseName);
        self::assertStringEndsWith('_test', $databaseName);

        // Only doctrine:migrations:migrate creates this table: the schema was not built by doctrine:schema:create
        self::assertTrue($connection->createSchemaManager()->tablesExist(['doctrine_migration_versions']));
    }
}
