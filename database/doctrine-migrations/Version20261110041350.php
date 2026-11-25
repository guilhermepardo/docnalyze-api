<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261110041350 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record moves into folders as folder activity: folder_accesses gets a type and the file or moved folder it is about, instead of a file access.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD type VARCHAR(32) NOT NULL DEFAULT 'file_accessed', ADD file_id CHAR(36) DEFAULT NULL, ADD moved_folder_id CHAR(36) DEFAULT NULL
        SQL);
        // Every existing row came from a file access: keep it, pointing at that access's file.
        $this->addSql(<<<'SQL'
            UPDATE folder_accesses INNER JOIN file_accesses ON file_accesses.id = folder_accesses.file_access_id SET folder_accesses.file_id = file_accesses.file_id
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ALTER type DROP DEFAULT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses DROP FOREIGN KEY `FK_2B816908C1E5D8B9`
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_2B816908C1E5D8B9 ON folder_accesses
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses DROP file_access_id
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD CONSTRAINT FK_2B81690893CB796C FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD CONSTRAINT FK_2B816908417D2205 FOREIGN KEY (moved_folder_id) REFERENCES folders (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_2B81690893CB796C ON folder_accesses (file_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_2B816908417D2205 ON folder_accesses (moved_folder_id)
        SQL);
    }

    /**
     * Folder activity cannot be linked back to the file access it came from, so rolling back clears it.
     */
    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DELETE FROM folder_accesses
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses DROP FOREIGN KEY FK_2B81690893CB796C
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses DROP FOREIGN KEY FK_2B816908417D2205
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_2B81690893CB796C ON folder_accesses
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_2B816908417D2205 ON folder_accesses
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD file_access_id CHAR(36) NOT NULL, DROP type, DROP file_id, DROP moved_folder_id
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE folder_accesses ADD CONSTRAINT `FK_2B816908C1E5D8B9` FOREIGN KEY (file_access_id) REFERENCES file_accesses (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_2B816908C1E5D8B9 ON folder_accesses (file_access_id)
        SQL);
    }
}
