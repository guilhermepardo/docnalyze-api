<?php

declare(strict_types=1);

namespace Database\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216170532 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add file_annotations (marks and text boxes users make on a PDF, kept apart from the file) and file_comments (the comment on each annotation, and the replies to it).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE file_annotations (viewer_id VARCHAR(64) NOT NULL, type VARCHAR(32) NOT NULL, page_index INT NOT NULL, bounds JSON NOT NULL, text LONGTEXT NOT NULL, style JSON NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, author_id CHAR(36) NOT NULL, UNIQUE INDEX file_annotations_file_viewer_id_unique (file_id, viewer_id), INDEX IDX_6A28E66793CB796C (file_id), INDEX IDX_6A28E667F675F31B (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE file_comments (body LONGTEXT NOT NULL, created_at DATETIME NOT NULL, edited_at DATETIME DEFAULT NULL, deleted_at DATETIME DEFAULT NULL, id CHAR(36) NOT NULL, annotation_id CHAR(36) NOT NULL, author_id CHAR(36) NOT NULL, parent_id CHAR(36) DEFAULT NULL, INDEX IDX_EECE19B7E075FC54 (annotation_id), INDEX IDX_EECE19B7F675F31B (author_id), INDEX IDX_EECE19B7727ACA70 (parent_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_annotations ADD CONSTRAINT FK_6A28E66793CB796C FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_annotations ADD CONSTRAINT FK_6A28E667F675F31B FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments ADD CONSTRAINT FK_EECE19B7E075FC54 FOREIGN KEY (annotation_id) REFERENCES file_annotations (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments ADD CONSTRAINT FK_EECE19B7F675F31B FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments ADD CONSTRAINT FK_EECE19B7727ACA70 FOREIGN KEY (parent_id) REFERENCES file_comments (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE file_annotations DROP FOREIGN KEY FK_6A28E66793CB796C
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_annotations DROP FOREIGN KEY FK_6A28E667F675F31B
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments DROP FOREIGN KEY FK_EECE19B7E075FC54
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments DROP FOREIGN KEY FK_EECE19B7F675F31B
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file_comments DROP FOREIGN KEY FK_EECE19B7727ACA70
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE file_annotations
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE file_comments
        SQL);
    }
}
