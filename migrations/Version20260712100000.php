<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260712100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add recognition area crop to meter photos';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meter_photo ADD recognition_area_left INT DEFAULT NULL');
        $this->addSql('ALTER TABLE meter_photo ADD recognition_area_top INT DEFAULT NULL');
        $this->addSql('ALTER TABLE meter_photo ADD recognition_area_width INT DEFAULT NULL');
        $this->addSql('ALTER TABLE meter_photo ADD recognition_area_height INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meter_photo DROP recognition_area_left');
        $this->addSql('ALTER TABLE meter_photo DROP recognition_area_top');
        $this->addSql('ALTER TABLE meter_photo DROP recognition_area_width');
        $this->addSql('ALTER TABLE meter_photo DROP recognition_area_height');
    }
}
