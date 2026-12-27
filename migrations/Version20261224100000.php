<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Returns the customer brought to the facility: who collected them there and when.
 */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add collected_at_facility_at and collected_at_facility_by_id to product_return.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return ADD collected_at_facility_at DATETIME DEFAULT NULL, ADD collected_at_facility_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE product_return ADD CONSTRAINT FK_C5E27EABFA958B4C FOREIGN KEY (collected_at_facility_by_id) REFERENCES user (id)');
        $this->addSql('CREATE INDEX IDX_C5E27EABFA958B4C ON product_return (collected_at_facility_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return DROP FOREIGN KEY FK_C5E27EABFA958B4C');
        $this->addSql('DROP INDEX IDX_C5E27EABFA958B4C ON product_return');
        $this->addSql('ALTER TABLE product_return DROP collected_at_facility_at, DROP collected_at_facility_by_id');
    }
}
