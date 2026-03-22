<?php

namespace App\Entity;

use App\Repository\BookRagIndexRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: BookRagIndexRepository::class)]
#[ORM\Table(name: 'book_rag_index')]
class BookRagIndex
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    // ✅ 1 index par cours
#[ORM\OneToOne(targetEntity: Book::class, inversedBy: 'ragIndex', cascade: ['persist'])]
#[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
private ?Book $book = null;




    #[ORM\Column(type: 'string', length: 64)]
    private string $contentHash;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBook(): ?Book
    {
        return $this->book;
    }

    public function setBook(?Book $book): self
    {
        $this->book = $book;
        return $this;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function setContentHash(string $hash): self
    {
        $this->contentHash = $hash;
        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $dt): self
    {
        $this->updatedAt = $dt;
        return $this;
    }
}
