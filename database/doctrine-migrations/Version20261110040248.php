<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261110040248 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the file_accesses table: each time a user was handed a signed URL to a file.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE file_accesses (ip_address VARCHAR(45) DEFAULT NULL, user_agent VARCHAR(255) DEFAULT NULL, accessed_at DATETIME NOT NULL, id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, INDEX file_accesses_file_accessed_at_index (file_id, accessed_at), INDEX IDX_5364457F93CB796C (file_id), INDEX IDX_5364457FA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses ADD CONSTRAINT FK_5364457F93CB796C FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses ADD CONSTRAINT FK_5364457FA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses DROP FOREIGN KEY FK_5364457F93CB796C
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_accesses DROP FOREIGN KEY FK_5364457FA76ED395
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE file_accesses
        SQL);
    }
}
