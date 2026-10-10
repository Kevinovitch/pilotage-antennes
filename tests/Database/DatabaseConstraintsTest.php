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

        $exception = $this->assertViolates('23505', 'uniq_active_intervention_per_antenna', self::INSERT_INTERVENTION, [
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

    public function testStatusOutsideTheEnumViolatesItsCheckConstraint(): void
    {
        $id = Uuid::v7()->toRfc4122();

        // Lowercase on purpose: a longer value would hit the varchar(4) length instead of the CHECK
        $this->assertViolates('23514', 'chk_antenna_status', "INSERT INTO antenna (id, name, city, status, created_at)
            VALUES (:id, 'LYO-TEST-0001', 'Lyon', 'down', '2026-10-10 08:00:00+00:00')", ['id' => $id]);

        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM antenna WHERE id = ?', [$id]));
    }

    public function testPriorityOutsideTheEnumViolatesItsCheckConstraint(): void
    {
        $antenna = AntennaFactory::createOne();

        $this->assertViolates('23514', 'chk_intervention_priority', self::INSERT_INTERVENTION, [
            'id' => Uuid::v7()->toRfc4122(),
            'antenna_id' => self::id($antenna),
            'priority' => 'URGENT',
            'created_at' => '2026-10-10 08:00:00+00:00',
            'ended_at' => null,
        ]);

        $this->assertNoIntervention($antenna);
    }

    public function testEndDateBeforeTheCreationDateViolatesItsCheckConstraint(): void
    {
        $antenna = AntennaFactory::createOne();

        $this->assertViolates('23514', 'chk_intervention_ended_after_created', self::INSERT_INTERVENTION, [
            'id' => Uuid::v7()->toRfc4122(),
            'antenna_id' => self::id($antenna),
            'priority' => 'LOW',
            'created_at' => '2026-10-10 08:00:00+00:00',
            'ended_at' => '2026-10-10 07:59:59+00:00',
        ]);

        $this->assertNoIntervention($antenna);
    }

    public function testDeletingAnAntennaWithAnInterventionViolatesTheForeignKey(): void
    {
        $antenna = AntennaFactory::createOne();
        $intervention = InterventionFactory::createOne(['antenna' => $antenna]);

        // Doctrine names the key FK_…; PostgreSQL folds the unquoted identifier to lowercase
        $this->assertViolates('23503', 'fk_d11814abb6fc8a64', 'DELETE FROM antenna WHERE id = :id', ['id' => self::id($antenna)]);

        self::assertSame(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM antenna WHERE id = ?', [self::id($antenna)]));
        self::assertSame(1, $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM intervention WHERE id = ?',
            [$intervention->getId()->toRfc4122()],
        ));
    }

    /**
     * Runs the statement in a savepoint: the failed statement would otherwise abort the whole DAMA transaction.
     *
     * @param array<string, mixed> $params
     */
    private function assertViolates(string $sqlState, string $constraint, string $sql, array $params): DriverException
    {
        $connection = $this->connection();
        $connection->createSavepoint('violation');
        try {
            $connection->executeStatement($sql, $params);
        } catch (DriverException $exception) {
            $connection->rollbackSavepoint('violation');
            self::assertSame($sqlState, $exception->getSQLState());
            self::assertStringContainsString(\sprintf('constraint "%s"', $constraint), $exception->getMessage());

            return $exception;
        }
        $connection->rollbackSavepoint('violation');

        self::fail(\sprintf('The statement was accepted: constraint "%s" did not apply.', $constraint));
    }

    private function assertNoIntervention(Antenna $antenna): void
    {
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM intervention WHERE antenna_id = ?', [self::id($antenna)]));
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
