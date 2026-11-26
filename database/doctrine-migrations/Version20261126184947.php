<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126184947 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add files.delivery_type: new uploads are authenticated assets; existing files stay public `upload` assets until migrated.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE files ADD delivery_type VARCHAR(16) DEFAULT 'upload' NOT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE files DROP delivery_type
        SQL);
    }
}
