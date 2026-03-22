<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260208203646 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE book_rag_chunk (id INT AUTO_INCREMENT NOT NULL, document_id INT NOT NULL, chunk_index INT NOT NULL, content LONGTEXT NOT NULL, embedding JSON NOT NULL, created_at DATETIME NOT NULL, book_id INT NOT NULL, INDEX IDX_D65E07E416A2B381 (book_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE book_rag_chunk ADD CONSTRAINT FK_D65E07E416A2B381 FOREIGN KEY (book_id) REFERENCES book (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE course_rag_chunk DROP FOREIGN KEY `FK_4651510E16A2B381`');
        $this->addSql('DROP TABLE course_rag_chunk');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE course_rag_chunk (id INT AUTO_INCREMENT NOT NULL, document_id INT NOT NULL, chunk_index INT NOT NULL, content LONGTEXT CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_unicode_ci`, embedding JSON NOT NULL, created_at DATETIME NOT NULL, book_id INT NOT NULL, INDEX IDX_4651510E16A2B381 (book_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('ALTER TABLE course_rag_chunk ADD CONSTRAINT `FK_4651510E16A2B381` FOREIGN KEY (book_id) REFERENCES book (id) ON UPDATE NO ACTION ON DELETE CASCADE');
        $this->addSql('ALTER TABLE book_rag_chunk DROP FOREIGN KEY FK_D65E07E416A2B381');
        $this->addSql('DROP TABLE book_rag_chunk');
    }
}
