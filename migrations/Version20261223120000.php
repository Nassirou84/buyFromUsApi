<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Return pickups: the driver's own inspection of each returned item (kept apart from the admin
 * inspection on product_return_item), and a refused pickup with its reason.
 */
final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add collection_checks, is_return_denied and denied_reason to assign_delivery, and is_denied_collection to product_return.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE assign_delivery ADD collection_checks JSON DEFAULT NULL, ADD is_return_denied TINYINT(1) DEFAULT NULL, ADD denied_reason LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE product_return ADD is_denied_collection TINYINT(1) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE assign_delivery DROP collection_checks, DROP is_return_denied, DROP denied_reason');
        $this->addSql('ALTER TABLE product_return DROP is_denied_collection');
    }
}
