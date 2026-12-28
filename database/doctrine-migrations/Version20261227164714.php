<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227164714 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create user_notifications: what each user is told about files shared with them and comments on files they can open.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE user_notifications (type VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, read_at DATETIME DEFAULT NULL, id CHAR(36) NOT NULL, recipient_id CHAR(36) NOT NULL, actor_id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, comment_id CHAR(36) DEFAULT NULL, INDEX user_notifications_recipient_created_at_index (recipient_id, created_at), INDEX IDX_8E8E1D83E92F8F78 (recipient_id), INDEX IDX_8E8E1D8310DAF24A (actor_id), INDEX IDX_8E8E1D8393CB796C (file_id), INDEX IDX_8E8E1D83F8697D13 (comment_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications ADD CONSTRAINT FK_8E8E1D83E92F8F78 FOREIGN KEY (recipient_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications ADD CONSTRAINT FK_8E8E1D8310DAF24A FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications ADD CONSTRAINT FK_8E8E1D8393CB796C FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications ADD CONSTRAINT FK_8E8E1D83F8697D13 FOREIGN KEY (comment_id) REFERENCES file_comments (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications DROP FOREIGN KEY FK_8E8E1D83E92F8F78
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications DROP FOREIGN KEY FK_8E8E1D8310DAF24A
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications DROP FOREIGN KEY FK_8E8E1D8393CB796C
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE user_notifications DROP FOREIGN KEY FK_8E8E1D83F8697D13
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE user_notifications
        SQL);
    }
}
