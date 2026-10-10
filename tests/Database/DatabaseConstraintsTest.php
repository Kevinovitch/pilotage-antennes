<?php

declare(strict_types=1);

namespace App\Tests\Database;

use App\Entity\Antenna;
use App\Factory\AntennaFactory;
use App\Factory\InterventionFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The guarantees hold even when the application code is bypassed: each write goes straight to PostgreSQL.
 */
final class DatabaseConstraintsTest extends KernelTestCase
{
    private const string INSERT_INTERVENTION = "INSERT INTO intervention (id, antenna_id, description, technician_identity, priority, created_at, ended_at)
        VALUES (:id, :antenna_id, 'Direct write', 'Script', :priority, :created_at, :ended_at)";

    public function testSecondActiveInterventionViolatesThePartialUniqueIndex(): void
    {
        $antenna = AntennaFactory::createOne();
        InterventionFactory::createOne(['antenna' => $antenna]);

        $exception = $this->assertViolates('uniq_active_intervention_per_antenna', self::INSERT_INTERVENTION, [
            'id' => Uuid::v7()->toRfc4122(),
            'antenna_id' => self::id($antenna),
            'priority' => 'LOW',
            'created_at' => '2026-10-10 08:00:00+00:00',
            'ended_at' => null,
        ]);

        self::assertInstanceOf(UniqueConstraintViolationException::class, $exception);
        self::assertSame(1, $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM intervention WHERE antenna_id = ? AND ended_at IS NULL',
            [self::id($antenna)],
        ));
    }

    /**
     * Runs the statement in a savepoint: the failed statement would otherwise abort the whole DAMA transaction.
     *
     * @param array<string, mixed> $params
     */
    private function assertViolates(string $constraint, string $sql, array $params): DriverException
    {
        $connection = $this->connection();
        $connection->createSavepoint('violation');
        try {
            $connection->executeStatement($sql, $params);
        } catch (DriverException $exception) {
            $connection->rollbackSavepoint('violation');
            self::assertStringContainsString(\sprintf('constraint "%s"', $constraint), $exception->getMessage());

            return $exception;
        }
        $connection->rollbackSavepoint('violation');

        self::fail(\sprintf('The statement was accepted: constraint "%s" did not apply.', $constraint));
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private static function id(Antenna $antenna): string
    {
        return $antenna->getId()->toRfc4122();
    }
}
