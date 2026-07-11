<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260711203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add consumption visibility flags to registers and calculated meters';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meter_register ADD is_hidden_in_consumption BOOLEAN NOT NULL DEFAULT false');
        $this->addSql('ALTER TABLE calculated_meter ADD is_hidden_in_consumption BOOLEAN NOT NULL DEFAULT false');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE calculated_meter DROP is_hidden_in_consumption');
        $this->addSql('ALTER TABLE meter_register DROP is_hidden_in_consumption');
    }
}
