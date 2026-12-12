<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A basket line keeps the price it was added at for 7 days (BasketItem::PRICE_LOCK_DAYS), protecting the
 * customer against USD-rate moves; past that, it refreshes to the current price for another 7 days.
 */
final class Version20261208140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add price_locked_until to basket_item.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE basket_item ADD price_locked_until DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE basket_item DROP price_locked_until');
    }
}
