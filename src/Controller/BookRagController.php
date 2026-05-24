<?php

namespace App\Controller;

use App\Entity\Book;
use App\Entity\BookRagChunk;
use App\Service\BookRagStrictQaService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/rag', name: 'rag_')]
final class BookRagController extends AbstractController
{
    public function __construct(
        private readonly BookRagStrictQaService $ragService,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('/', name: 'index')]
    public function index(): Response
    {
        $books = $this->em->getRepository(Book::class)->findAll();

        // Pour chaque book, on vérifie si des chunks existent
        $booksData = array_map(function (Book $book) {
            $count = $this->em->getRepository(BookRagChunk::class)
                ->count(['book' => $book]);
            return ['book' => $book, 'indexed' => $count > 0, 'chunks' => $count];
        }, $books);

        return $this->render('rag/index.html.twig', [
            'books_data' => $booksData,
        ]);
    }

    #[Route('/book/{id}', name: 'chat', requirements: ['id' => '\d+'])]
    public function chat(Book $book): Response
    {
        $chunkCount = $this->em->getRepository(BookRagChunk::class)
            ->count(['book' => $book]);

        return $this->render('rag/chat.html.twig', [
            'book'        => $book,
            'is_indexed'  => $chunkCount > 0,
            'chunk_count' => $chunkCount,
        ]);
    }

    /**
     * Lance l'embedding en arrière-plan via la commande Symfony
     */
    #[Route('/book/{id}/embed', name: 'embed', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function embed(Book $book): JsonResponse
    {
        $chunkCount = $this->em->getRepository(BookRagChunk::class)
            ->count(['book' => $book]);

        if ($chunkCount > 0) {
            return $this->json(['status' => 'already_indexed', 'chunks' => $chunkCount]);
        }

        // Lance la commande en arrière-plan (non-bloquant)
        $process = Process::fromShellCommandline(
            sprintf(
                'php %s/bin/console app:rag:embed-book %d > /tmp/rag_embed_%d.log 2>&1 &',
                $this->getParameter('kernel.project_dir'),
                $book->getId(),
                $book->getId()
            )
        );
        $process->start();

        return $this->json(['status' => 'started', 'book_id' => $book->getId()]);
    }

    /**
     * Vérifie le statut de l'indexation (polling)
     */
    #[Route('/book/{id}/embed/status', name: 'embed_status', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function embedStatus(Book $book): JsonResponse
    {
        $chunkCount = $this->em->getRepository(BookRagChunk::class)
            ->count(['book' => $book]);

        // Lire les logs si dispo
        $logFile = '/tmp/rag_embed_' . $book->getId() . '.log';
        $log     = file_exists($logFile) ? file_get_contents($logFile) : '';

        return $this->json([
            'indexed' => $chunkCount > 0,
            'chunks'  => $chunkCount,
            'log'     => $log,
        ]);
    }

    /**
     * Endpoint AJAX question → réponse RAG
     */
    #[Route('/book/{id}/ask', name: 'ask', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function ask(Book $book, Request $request): JsonResponse
    {
        $chunkCount = $this->em->getRepository(BookRagChunk::class)
            ->count(['book' => $book]);

        if ($chunkCount === 0) {
            return $this->json(['error' => 'Document non indexé. Lancez l\'analyse d\'abord.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $data     = json_decode($request->getContent(), true);
        $question = trim((string)($data['question'] ?? ''));
        $topK     = max(1, min(20, (int)($data['topK'] ?? 6)));
        $minScore = max(0.0, min(1.0, (float)($data['minScore'] ?? 0.35)));

        if ($question === '') {
            return $this->json(['error' => 'Question vide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->ragService->ask($book->getId(), $question, $topK, $minScore);
        } catch (\Throwable $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $answer  = (string)($result['answer'] ?? '');
        $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];
        $usedIds = is_array($result['used_chunk_ids'] ?? null) ? $result['used_chunk_ids'] : [];

        $usedPages = [];
        foreach ($sources as $s) {
            $id = $s['id'] ?? null;
            if ($id === null) continue;
            if (in_array((string)$id, array_map('strval', $usedIds), true)) {
                $page = $s['pageNumber'] ?? $s['page'] ?? null;
                if (is_numeric($page)) $usedPages[] = (int)$page;
            }
        }
        $usedPages = array_values(array_unique(array_filter($usedPages)));
        sort($usedPages);

        return $this->json([
            'answer'     => $answer,
            'sources'    => $sources,
            'used_ids'   => $usedIds,
            'used_pages' => $usedPages,
        ]);
    }
}
