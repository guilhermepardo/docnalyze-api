<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261107060122 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Switch users.id to UUID and drop the orphaned files table.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DROP TABLE IF EXISTS files
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE users CHANGE id id CHAR(36) NOT NULL
        SQL);
        $this->addSql(<<<'SQL'
            UPDATE users SET id = UUID() WHERE CHAR_LENGTH(id) <> 36
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('UUID primary keys cannot be converted back to auto-increment integers.');
    }
}
