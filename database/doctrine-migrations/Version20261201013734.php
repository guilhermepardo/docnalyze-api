<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201013734 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add file_accesses.type and shared_with_id: sharing a file is recorded as a file action (for Recent files); existing rows count as opened.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses ADD type VARCHAR(32) DEFAULT 'opened' NOT NULL, ADD shared_with_id CHAR(36) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses ADD CONSTRAINT FK_5364457FD14FE63F FOREIGN KEY (shared_with_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_5364457FD14FE63F ON file_accesses (shared_with_id)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses DROP FOREIGN KEY FK_5364457FD14FE63F
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_5364457FD14FE63F ON file_accesses
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses DROP type, DROP shared_with_id
        SQL);
    }
}
