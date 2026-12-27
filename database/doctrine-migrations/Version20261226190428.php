<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226190428 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create activities, one row per action on a file or folder, and copy file_accesses and the moves of folder_accesses into it. Those two tables are no longer used, but kept until a later migration drops them.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE activities (type VARCHAR(32) NOT NULL, ip_address VARCHAR(45) DEFAULT NULL, user_agent VARCHAR(255) DEFAULT NULL, occurred_at DATETIME NOT NULL, id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, file_id CHAR(36) DEFAULT NULL, folder_id CHAR(36) DEFAULT NULL, target_user_id CHAR(36) DEFAULT NULL, INDEX activities_file_occurred_at_index (file_id, occurred_at), INDEX activities_folder_occurred_at_index (folder_id, occurred_at), INDEX IDX_B5F1AFE5A76ED395 (user_id), INDEX IDX_B5F1AFE593CB796C (file_id), INDEX IDX_B5F1AFE5162CB942 (folder_id), INDEX IDX_B5F1AFE56C066AFE (target_user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE activities ADD CONSTRAINT FK_B5F1AFE5A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE activities ADD CONSTRAINT FK_B5F1AFE593CB796C FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE activities ADD CONSTRAINT FK_B5F1AFE5162CB942 FOREIGN KEY (folder_id) REFERENCES folders (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE activities ADD CONSTRAINT FK_B5F1AFE56C066AFE FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO activities (id, type, user_id, file_id, target_user_id, ip_address, user_agent, occurred_at)
            SELECT id, CONCAT('file_', type), user_id, file_id, shared_with_id, ip_address, user_agent, accessed_at FROM file_accesses
        SQL);
        // A move has a row for every folder on the path it was moved to: keep one. Files being opened are in file_accesses too.
        $this->addSql(<<<'SQL'
            INSERT INTO activities (id, type, user_id, file_id, folder_id, occurred_at)
            SELECT MIN(id), type, user_id, file_id, moved_folder_id, accessed_at FROM folder_accesses
            WHERE type IN ('file_moved', 'folder_moved')
            GROUP BY type, user_id, file_id, moved_folder_id, accessed_at
        SQL);
    }

    public function down(Schema $schema): void
    {
        // What was recorded since is lost: the old tables still have what was copied from them.
        $this->addSql('DROP TABLE activities');
    }
}
