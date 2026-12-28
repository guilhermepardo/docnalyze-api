<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228142036 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the ingestion status to files: whether docnalyze-rag has indexed their text. Existing files start as pending.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE files ADD ingestion_status VARCHAR(16) DEFAULT 'pending' NOT NULL, ADD ingestion_error VARCHAR(255) DEFAULT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE files DROP ingestion_status, DROP ingestion_error
        SQL);
    }
}
