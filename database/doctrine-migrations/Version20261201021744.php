<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Illuminate\Support\Str;

final class Version20261201021744 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user_contacts (users each user knows, kept after unsharing), backfilled from the users files were shared between (current shares and recorded share actions).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE user_contacts (created_at DATETIME NOT NULL, last_interaction_at DATETIME NOT NULL, id CHAR(36) NOT NULL, owner_id CHAR(36) NOT NULL, contact_id CHAR(36) NOT NULL, INDEX user_contacts_owner_last_interaction_at_index (owner_id, last_interaction_at), UNIQUE INDEX user_contacts_owner_contact_unique (owner_id, contact_id), INDEX IDX_D3CDF1737E3C61F9 (owner_id), INDEX IDX_D3CDF173E7A1254A (contact_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_contacts ADD CONSTRAINT FK_D3CDF1737E3C61F9 FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_contacts ADD CONSTRAINT FK_D3CDF173E7A1254A FOREIGN KEY (contact_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);

        $this->backfillContacts();
    }

    /**
     * Every pair of users a file was ever shared between (current shares, plus shares recorded as file
     * actions), as contacts of each other: created at the earliest share, last interaction at the
     * latest, as {@see \App\Services\Users\ContactService::connect()} records them. Removing a
     * share is not an interaction, as there.
     */
    private function backfillContacts(): void
    {
        $pairs = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT owner_id, contact_id, MIN(shared_at) AS first_shared_at, MAX(shared_at) AS last_interaction_at
            FROM (
                SELECT files.user_id AS owner_id, file_shares.user_id AS contact_id, file_shares.created_at AS shared_at
                FROM file_shares JOIN files ON files.id = file_shares.file_id
                UNION ALL
                SELECT file_shares.user_id, files.user_id, file_shares.created_at
                FROM file_shares JOIN files ON files.id = file_shares.file_id
                UNION ALL
                SELECT user_id, shared_with_id, accessed_at
                FROM file_accesses WHERE type = 'shared' AND shared_with_id IS NOT NULL
                UNION ALL
                SELECT shared_with_id, user_id, accessed_at
                FROM file_accesses WHERE type = 'shared' AND shared_with_id IS NOT NULL
            ) AS shares
            WHERE owner_id <> contact_id
            GROUP BY owner_id, contact_id
        SQL);

        foreach ($pairs as $pair) {
            $this->addSql(
                'INSERT INTO user_contacts (id, owner_id, contact_id, created_at, last_interaction_at) VALUES (?, ?, ?, ?, ?)',
                [(string) Str::uuid7(), $pair['owner_id'], $pair['contact_id'], $pair['first_shared_at'], $pair['last_interaction_at']],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE user_contacts DROP FOREIGN KEY FK_D3CDF1737E3C61F9
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_contacts DROP FOREIGN KEY FK_D3CDF173E7A1254A
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE user_contacts
        SQL);
    }
}
