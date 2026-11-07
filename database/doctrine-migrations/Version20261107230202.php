<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261107230202 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the folders table and link files to their folder.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE folders (name VARCHAR(255) NOT NULL, path VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, parent_id CHAR(36) DEFAULT NULL, UNIQUE INDEX folders_user_path_unique (user_id, path), INDEX IDX_FE37D30FA76ED395 (user_id), INDEX IDX_FE37D30F727ACA70 (parent_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folders ADD CONSTRAINT FK_FE37D30FA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folders ADD CONSTRAINT FK_FE37D30F727ACA70 FOREIGN KEY (parent_id) REFERENCES folders (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE files ADD folder_id CHAR(36) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE files ADD CONSTRAINT FK_6354059162CB942 FOREIGN KEY (folder_id) REFERENCES folders (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_6354059162CB942 ON files (folder_id)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE files DROP FOREIGN KEY FK_6354059162CB942
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_6354059162CB942 ON files
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE files DROP folder_id
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folders DROP FOREIGN KEY FK_FE37D30FA76ED395
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folders DROP FOREIGN KEY FK_FE37D30F727ACA70
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE folders
        SQL);
    }
}
