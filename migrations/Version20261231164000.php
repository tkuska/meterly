<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231164000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember the original meter photo and clockwise rotation for repeatable edits';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meter_photo ADD original_photo_id INT DEFAULT NULL, ADD rotation INT DEFAULT 0 NOT NULL');
        $this->addSql('CREATE INDEX idx_meter_photo_original ON meter_photo (original_photo_id)');
        $this->addSql('ALTER TABLE meter_photo ADD CONSTRAINT fk_meter_photo_original FOREIGN KEY (original_photo_id) REFERENCES meter_photo (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE meter_photo ADD CONSTRAINT chk_meter_photo_rotation CHECK (rotation BETWEEN 0 AND 359)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meter_photo DROP original_photo_id, DROP rotation');
    }
}
