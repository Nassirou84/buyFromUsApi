<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-user marketing/engagement notification preferences (App\Entity\UserProfile), one row per
 * user, all defaulting to enabled; backfills existing users so every account has a row.
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create user_profile table (notification preferences, one row per user).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_profile (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, cart_reminder TINYINT(1) NOT NULL, cart_price_drop TINYINT(1) NOT NULL, wishlist_reminder TINYINT(1) NOT NULL, promo_code_expiring TINYINT(1) NOT NULL, promo_code_offer TINYINT(1) NOT NULL, personalized_recommendations TINYINT(1) NOT NULL, review_request TINYINT(1) NOT NULL, inactivity_reminder TINYINT(1) NOT NULL, deal_started TINYINT(1) NOT NULL, UNIQUE INDEX UNIQ_1DCDBF34A76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE user_profile ADD CONSTRAINT FK_1DCDBF34A76ED395 FOREIGN KEY (user_id) REFERENCES user (id)');
        $this->addSql('INSERT INTO user_profile (user_id, cart_reminder, cart_price_drop, wishlist_reminder, promo_code_expiring, promo_code_offer, personalized_recommendations, review_request, inactivity_reminder, deal_started) SELECT id, 1, 1, 1, 1, 1, 1, 1, 1, 1 FROM user');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_profile DROP FOREIGN KEY FK_1DCDBF34A76ED395');
        $this->addSql('DROP TABLE user_profile');
    }
}
