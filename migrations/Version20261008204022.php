<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261008204022 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create antenna and intervention tables, with CHECK constraints and the partial unique index on active interventions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE antenna (id UUID NOT NULL, name VARCHAR(255) NOT NULL, city VARCHAR(100) NOT NULL, status VARCHAR(4) DEFAULT \'UP\' NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_antenna_city_status ON antenna (city, status)');
        $this->addSql('CREATE TABLE intervention (id UUID NOT NULL, antenna_id UUID NOT NULL, description TEXT NOT NULL, technician_identity VARCHAR(255) NOT NULL, priority VARCHAR(6) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, ended_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        // No separate (antenna_id) index for the foreign key: idx_intervention_antenna_created_at already starts with it
        $this->addSql('CREATE INDEX idx_intervention_antenna_created_at ON intervention (antenna_id, created_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_active_intervention_per_antenna ON intervention (antenna_id) WHERE (ended_at IS NULL)');
        $this->addSql('ALTER TABLE intervention ADD CONSTRAINT FK_D11814ABB6FC8A64 FOREIGN KEY (antenna_id) REFERENCES antenna (id) ON DELETE RESTRICT NOT DEFERRABLE');

        // Doctrine does not generate CHECK constraints
        $this->addSql('ALTER TABLE antenna ADD CONSTRAINT chk_antenna_status CHECK (status IN (\'UP\', \'DOWN\'))');
        $this->addSql('ALTER TABLE intervention ADD CONSTRAINT chk_intervention_priority CHECK (priority IN (\'LOW\', \'MEDIUM\', \'HIGH\'))');
        $this->addSql('ALTER TABLE intervention ADD CONSTRAINT chk_intervention_ended_after_created CHECK (ended_at IS NULL OR ended_at >= created_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE intervention');
        $this->addSql('DROP TABLE antenna');
    }
}
