<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Counts the storefront's "Was this helpful?" answers under each FAQ question.
 */
final class Version20261206120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add faq.helpful_count and faq.not_helpful_count.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE faq ADD helpful_count INT DEFAULT 0 NOT NULL, ADD not_helpful_count INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE faq DROP helpful_count, DROP not_helpful_count');
    }
}
