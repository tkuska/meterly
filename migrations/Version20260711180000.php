<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260711180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add status and completeness tracking to reading sessions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE reading_session ADD status VARCHAR(255) NOT NULL DEFAULT 'open'");
        $this->addSql('ALTER TABLE reading_session ADD expected_reading_count INT NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE reading_session ADD closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_reading_session_status ON reading_session (status)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_reading_session_status');
        $this->addSql('ALTER TABLE reading_session DROP COLUMN closed_at');
        $this->addSql('ALTER TABLE reading_session DROP COLUMN expected_reading_count');
        $this->addSql('ALTER TABLE reading_session DROP COLUMN status');
    }
}
