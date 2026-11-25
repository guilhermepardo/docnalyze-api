<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261107191901 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the files table for Cloudinary uploads.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE files (asset_id VARCHAR(64) NOT NULL, public_id VARCHAR(512) NOT NULL, resource_type VARCHAR(16) NOT NULL, original_filename VARCHAR(255) NOT NULL, format VARCHAR(32) DEFAULT NULL, bytes BIGINT NOT NULL, version BIGINT NOT NULL, secure_url VARCHAR(2048) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, UNIQUE INDEX UNIQ_63540595DA1941 (asset_id), INDEX IDX_6354059A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE files ADD CONSTRAINT FK_6354059A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE files DROP FOREIGN KEY FK_6354059A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE files
        SQL);
    }
}
