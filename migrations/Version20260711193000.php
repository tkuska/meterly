<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260711193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop obsolete meter location column';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meter DROP COLUMN location');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meter ADD location VARCHAR(255) DEFAULT NULL');
    }
}
