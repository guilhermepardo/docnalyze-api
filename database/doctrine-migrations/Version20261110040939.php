<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261110040939 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the folder_accesses table: activity in a folder from file accesses in it or its subfolders.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE folder_accesses (accessed_at DATETIME NOT NULL, id CHAR(36) NOT NULL, folder_id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, file_access_id CHAR(36) NOT NULL, INDEX folder_accesses_folder_accessed_at_index (folder_id, accessed_at), INDEX IDX_2B816908162CB942 (folder_id), INDEX IDX_2B816908A76ED395 (user_id), INDEX IDX_2B816908C1E5D8B9 (file_access_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD CONSTRAINT FK_2B816908162CB942 FOREIGN KEY (folder_id) REFERENCES folders (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD CONSTRAINT FK_2B816908A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD CONSTRAINT FK_2B816908C1E5D8B9 FOREIGN KEY (file_access_id) REFERENCES file_accesses (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses DROP FOREIGN KEY FK_2B816908162CB942
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses DROP FOREIGN KEY FK_2B816908A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses DROP FOREIGN KEY FK_2B816908C1E5D8B9
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE folder_accesses
        SQL);
    }
}
