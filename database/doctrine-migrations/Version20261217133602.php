<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217133602 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Delete comments completely: remove the ones kept only for their replies, with those replies and their annotations, and file_comments.deleted_at.';
    }

    public function up(Schema $schema): void
    {
        // The replies and annotations go with them, through the foreign keys.
        $this->addSql('DELETE FROM file_comments WHERE deleted_at IS NOT NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments DROP deleted_at
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments ADD deleted_at DATETIME DEFAULT NULL
        SQL);
    }
}
