<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Inventory added by hand from the manager: the scanned serial number (indexed, looked up on every scan),
 * the admin who added it and when its quantity last changed.
 */
final class Version20261209194401 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add serial_number, added_by_id and updated_at to inventory.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inventory ADD serial_number VARCHAR(100) DEFAULT NULL, ADD updated_at DATETIME DEFAULT NULL, ADD added_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE inventory ADD CONSTRAINT FK_B12D4A3655B127A4 FOREIGN KEY (added_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_inventory_serial_number ON inventory (serial_number)');
        $this->addSql('CREATE INDEX IDX_B12D4A3655B127A4 ON inventory (added_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inventory DROP FOREIGN KEY FK_B12D4A3655B127A4');
        $this->addSql('DROP INDEX idx_inventory_serial_number ON inventory');
        $this->addSql('DROP INDEX IDX_B12D4A3655B127A4 ON inventory');
        $this->addSql('ALTER TABLE inventory DROP serial_number, DROP updated_at, DROP added_by_id');
    }
}
