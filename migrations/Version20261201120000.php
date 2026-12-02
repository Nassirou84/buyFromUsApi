<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Records whether a basket item was added from the storefront's "often bought together" modal.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add basket_item.is_from_related.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE basket_item ADD is_from_related TINYINT(1) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE basket_item DROP is_from_related');
    }
}
