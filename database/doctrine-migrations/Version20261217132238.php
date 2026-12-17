<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217132238 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Put comments on the file itself, with an optional annotation, instead of on an annotation (file_comments.file_id and file_annotations.comment_id replace file_comments.annotation_id and file_annotations.author_id).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file_annotations DROP FOREIGN KEY FK_6A28E667F675F31B');
        $this->addSql('ALTER TABLE file_comments DROP FOREIGN KEY FK_EECE19B7E075FC54');
        $this->addSql('ALTER TABLE file_annotations ADD comment_id CHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE file_comments ADD file_id CHAR(36) DEFAULT NULL');

        $this->addSql('UPDATE file_annotations a JOIN file_comments c ON c.annotation_id = a.id AND c.parent_id IS NULL SET a.comment_id = c.id');
        $this->addSql('UPDATE file_comments c JOIN file_annotations a ON a.id = c.annotation_id SET c.file_id = a.file_id');

        $this->addSql('ALTER TABLE file_annotations DROP INDEX IDX_6A28E667F675F31B, DROP author_id, CHANGE comment_id comment_id CHAR(36) NOT NULL');
        $this->addSql('ALTER TABLE file_comments DROP INDEX IDX_EECE19B7E075FC54, DROP annotation_id, CHANGE file_id file_id CHAR(36) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6A28E667F8697D13 ON file_annotations (comment_id)');
        $this->addSql('CREATE INDEX IDX_EECE19B793CB796C ON file_comments (file_id)');
        $this->addSql('ALTER TABLE file_annotations ADD CONSTRAINT FK_6A28E667F8697D13 FOREIGN KEY (comment_id) REFERENCES file_comments (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE file_comments ADD CONSTRAINT FK_EECE19B793CB796C FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE');
    }

    /**
     * Comments without an annotation have no place in the old tables: they are deleted, with their replies.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file_annotations DROP FOREIGN KEY FK_6A28E667F8697D13');
        $this->addSql('ALTER TABLE file_comments DROP FOREIGN KEY FK_EECE19B793CB796C');
        $this->addSql('ALTER TABLE file_annotations ADD author_id CHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE file_comments ADD annotation_id CHAR(36) DEFAULT NULL');

        $this->addSql('UPDATE file_comments c JOIN file_annotations a ON a.comment_id = COALESCE(c.parent_id, c.id) SET c.annotation_id = a.id');
        $this->addSql('UPDATE file_annotations a JOIN file_comments c ON c.id = a.comment_id SET a.author_id = c.author_id');
        $this->addSql('DELETE FROM file_comments WHERE annotation_id IS NULL');

        $this->addSql('ALTER TABLE file_annotations DROP INDEX UNIQ_6A28E667F8697D13, DROP comment_id, CHANGE author_id author_id CHAR(36) NOT NULL');
        $this->addSql('ALTER TABLE file_comments DROP INDEX IDX_EECE19B793CB796C, DROP file_id, CHANGE annotation_id annotation_id CHAR(36) NOT NULL');
        $this->addSql('CREATE INDEX IDX_6A28E667F675F31B ON file_annotations (author_id)');
        $this->addSql('CREATE INDEX IDX_EECE19B7E075FC54 ON file_comments (annotation_id)');
        $this->addSql('ALTER TABLE file_annotations ADD CONSTRAINT FK_6A28E667F675F31B FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE file_comments ADD CONSTRAINT FK_EECE19B7E075FC54 FOREIGN KEY (annotation_id) REFERENCES file_annotations (id) ON DELETE CASCADE');
    }
}
