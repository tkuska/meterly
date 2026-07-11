<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260711201000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add decimal scale to calculated meters';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE calculated_meter ADD scale INT DEFAULT 3 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE calculated_meter DROP scale');
    }
}
