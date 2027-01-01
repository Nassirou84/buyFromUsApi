<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the photo and time of a collected return item dropped off at the facility.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return_item ADD drop_off_photo VARCHAR(255) DEFAULT NULL, ADD dropped_off_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return_item DROP drop_off_photo, DROP dropped_off_at');
    }
}
