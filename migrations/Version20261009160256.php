<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261009160256 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the antenna list order (created_at, id)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_antenna_created_at_id ON antenna (created_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_antenna_created_at_id');
    }
}
