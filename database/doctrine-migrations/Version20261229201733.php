<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229201733 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create conversations and chat_messages: each user\'s chats and what they wrote in them.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE conversations (title VARCHAR(80) NOT NULL, created_at DATETIME NOT NULL, last_message_at DATETIME NOT NULL, id CHAR(36) NOT NULL, user_id CHAR(36) NOT NULL, INDEX conversations_user_last_message_at_index (user_id, last_message_at), INDEX IDX_C2521BF1A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE chat_messages (body LONGTEXT NOT NULL, created_at DATETIME NOT NULL, id CHAR(36) NOT NULL, conversation_id CHAR(36) NOT NULL, INDEX IDX_EF20C9A69AC0396 (conversation_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE conversations ADD CONSTRAINT FK_C2521BF1A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chat_messages ADD CONSTRAINT FK_EF20C9A69AC0396 FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE chat_messages DROP FOREIGN KEY FK_EF20C9A69AC0396
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE conversations DROP FOREIGN KEY FK_C2521BF1A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE chat_messages
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE conversations
        SQL);
    }
}
