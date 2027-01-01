<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Product returns: who checked the returned items (serial numbers) before inspection, and when.
 */
final class Version20261231100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add items_verified_at and items_verified_by_id to product_return.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return ADD items_verified_at DATETIME DEFAULT NULL, ADD items_verified_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE product_return ADD CONSTRAINT FK_C5E27EABBF5199ED FOREIGN KEY (items_verified_by_id) REFERENCES user (id)');
        $this->addSql('CREATE INDEX IDX_C5E27EABBF5199ED ON product_return (items_verified_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return DROP FOREIGN KEY FK_C5E27EABBF5199ED');
        $this->addSql('DROP INDEX IDX_C5E27EABBF5199ED ON product_return');
        $this->addSql('ALTER TABLE product_return DROP items_verified_at, DROP items_verified_by_id');
    }
}
