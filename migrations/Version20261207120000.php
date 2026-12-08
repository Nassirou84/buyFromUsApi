<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The homepage slider of the storefront and of the mobile app, independent from the banners.
 */
final class Version20261207120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create home_slider (one row per platform: products, deals or collections showcase).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE home_slider (id INT AUTO_INCREMENT NOT NULL, updated_by_id INT DEFAULT NULL, platform VARCHAR(16) NOT NULL, mode VARCHAR(16) NOT NULL, is_active TINYINT(1) NOT NULL, title VARCHAR(120) DEFAULT NULL, interval_seconds INT NOT NULL, item_ids JSON NOT NULL, updated_at DATETIME NOT NULL, INDEX IDX_HOME_SLIDER_UPDATED_BY (updated_by_id), UNIQUE INDEX UNIQ_HOME_SLIDER_PLATFORM (platform), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE home_slider ADD CONSTRAINT FK_HOME_SLIDER_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE home_slider DROP FOREIGN KEY FK_HOME_SLIDER_UPDATED_BY');
        $this->addSql('DROP TABLE home_slider');
    }
}
