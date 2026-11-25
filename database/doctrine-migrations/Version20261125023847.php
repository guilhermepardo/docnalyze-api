<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125023847 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Split users.name into first_name and last_name (first word / the rest).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE users ADD last_name VARCHAR(255) NOT NULL DEFAULT '', CHANGE name first_name VARCHAR(255) NOT NULL
        SQL);
        // last_name must be filled before first_name is truncated to its first word.
        $this->addSql(<<<'SQL'
            UPDATE users
            SET last_name = TRIM(SUBSTRING(TRIM(first_name), LOCATE(' ', TRIM(first_name)) + 1)),
                first_name = SUBSTRING_INDEX(TRIM(first_name), ' ', 1)
            WHERE LOCATE(' ', TRIM(first_name)) > 0
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE users ALTER last_name DROP DEFAULT
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE users SET first_name = TRIM(CONCAT(first_name, ' ', last_name))
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE users CHANGE first_name name VARCHAR(255) NOT NULL, DROP last_name
        SQL);
    }
}
