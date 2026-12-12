<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Collections get a type (standard, or gift for the app's Discover > Gifts section) and a slug. The existing
 * collections are standard; run app:collections:fill-slugs once to give them their slug.
 */
final class Version20261207130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add type and slug to product_collection.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE product_collection ADD slug VARCHAR(160) DEFAULT NULL, ADD type VARCHAR(20) DEFAULT 'standard' NOT NULL");
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6F2A3A19989D9B62 ON product_collection (slug)');
        $this->addSql('CREATE INDEX IDX_COLLECTION_TYPE ON product_collection (is_active, type)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_COLLECTION_TYPE ON product_collection');
        $this->addSql('DROP INDEX UNIQ_6F2A3A19989D9B62 ON product_collection');
        $this->addSql('ALTER TABLE product_collection DROP slug, DROP type');
    }
}
