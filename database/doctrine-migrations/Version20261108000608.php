<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261108000608 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the file_shares table: which users each file is shared with.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE file_shares (created_at DATETIME NOT NULL, id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, UNIQUE INDEX file_shares_file_user_unique (file_id, user_id), INDEX IDX_284857C393CB796C (file_id), INDEX IDX_284857C3A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_shares ADD CONSTRAINT FK_284857C393CB796C FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_shares ADD CONSTRAINT FK_284857C3A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE file_shares DROP FOREIGN KEY FK_284857C393CB796C
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_shares DROP FOREIGN KEY FK_284857C3A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE file_shares
        SQL);
    }
}
