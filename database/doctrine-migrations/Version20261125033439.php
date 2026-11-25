<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125033439 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add users.google_id for Google sign-in and allow passwordless (Google-only) accounts.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE users ADD google_id VARCHAR(255) DEFAULT NULL, CHANGE password password VARCHAR(255) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_1483A5E976F5C865 ON users (google_id)
        SQL);
    }

    public function down(Schema $schema): void
    {
        // Fails while Google-only users (password IS NULL) exist; they must be removed or given a password first.
        $this->addSql(<<<'SQL'
            DROP INDEX UNIQ_1483A5E976F5C865 ON users
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE users DROP google_id, CHANGE password password VARCHAR(255) NOT NULL
        SQL);
    }
}
