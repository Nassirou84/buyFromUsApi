<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Automobiles: an optional picture per vehicle.
 */
final class Version20270101100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add image_url to automobile.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE automobile ADD image_url LONGTEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE automobile DROP image_url');
    }
}
