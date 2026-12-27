<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Products: the current supplier link and the seller's id (ASIN), both optional in the database.
 */
final class Version20261224180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add current_supplier_link and seller_asin to product.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product ADD current_supplier_link LONGTEXT DEFAULT NULL, ADD seller_asin VARCHAR(64) DEFAULT NULL');
        // Scraped products already know where they come from.
        $this->addSql('UPDATE product SET current_supplier_link = scrapping_url WHERE scrapping_url IS NOT NULL AND scrapping_url <> \'\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product DROP current_supplier_link, DROP seller_asin');
    }
}
