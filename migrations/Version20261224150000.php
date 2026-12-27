<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Returns an admin opened on a customer's behalf: which admin.
 */
final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add created_by_id to product_return.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return ADD created_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE product_return ADD CONSTRAINT FK_C5E27EABB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id)');
        $this->addSql('CREATE INDEX IDX_C5E27EABB03A8386 ON product_return (created_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_return DROP FOREIGN KEY FK_C5E27EABB03A8386');
        $this->addSql('DROP INDEX IDX_C5E27EABB03A8386 ON product_return');
        $this->addSql('ALTER TABLE product_return DROP created_by_id');
    }
}
