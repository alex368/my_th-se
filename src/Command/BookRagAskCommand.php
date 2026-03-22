<?php

namespace App\Command;

use App\Service\BookRagStrictQaService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:rag:ask-book',
    description: 'Pose une question en RAG strict (réponse sourcée par chunks uniquement)'
)]
final class BookRagAskCommand extends Command
{
    public function __construct(private readonly BookRagStrictQaService $rag)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('bookId', InputArgument::REQUIRED, 'ID du Book')
            ->addArgument('question', InputArgument::REQUIRED, 'Question')
            ->addOption('topK', null, InputOption::VALUE_REQUIRED, 'Nb chunks', 8)
            ->addOption('minScore', null, InputOption::VALUE_REQUIRED, 'Seuil pertinence', 0.20);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $bookId   = (int) $input->getArgument('bookId');
        $question = (string) $input->getArgument('question');
        $topK     = (int) $input->getOption('topK');
        $minScore = (float) $input->getOption('minScore');

        $res = $this->rag->ask($bookId, $question, $topK, $minScore);

        $answer = (string) ($res['answer'] ?? '');
        $sources = is_array($res['sources'] ?? null) ? $res['sources'] : [];
        $usedIds = is_array($res['used_chunk_ids'] ?? null) ? $res['used_chunk_ids'] : [];

        // Pages utilisées (à partir des chunks réellement cités / utilisés)
        $usedPages = [];
        $usedChunksWithPages = [];

        foreach ($sources as $s) {
            $id = $s['id'] ?? null;
            if ($id === null) continue;

            if (in_array((string)$id, array_map('strval', $usedIds), true)) {
                $page = $s['pageNumber'] ?? $s['page'] ?? null;
                if (is_numeric($page)) {
                    $usedPages[] = (int)$page;
                }
                $usedChunksWithPages[] = [
                    'id' => $id,
                    'page' => is_numeric($page) ? (int)$page : null,
                ];
            }
        }

        $usedPages = array_values(array_unique(array_filter($usedPages)));
        sort($usedPages);

        // Ajoute un suffix “Sources” à la réponse si pages dispo
        if ($usedPages) {
            $answer .= "\n\nSources (pages): " . implode(', ', array_map(fn($p) => "p.$p", $usedPages));
        } elseif (!empty($usedIds)) {
            $answer .= "\n\nSources (chunks): " . implode(', ', array_map(fn($id) => "#$id", $usedIds));
        } else {
            $answer .= "\n\nSources: aucune (pas de chunk suffisamment pertinent).";
        }

        $output->writeln('');
        $output->writeln('<info>Réponse:</info>');
        $output->writeln(str_repeat('-', 80));
        $output->writeln($answer);
        $output->writeln(str_repeat('-', 80));
        $output->writeln('');

        $output->writeln('<comment>Sources candidates (topK):</comment>');
        foreach ($sources as $s) {
            $id = $s['id'] ?? '?';
            $idx = $s['chunkIndex'] ?? '?';
            $score = isset($s['score']) ? number_format((float)$s['score'], 4) : '????';
            $page = $s['pageNumber'] ?? $s['page'] ?? null;

            $pageTxt = is_numeric($page) ? " page=" . (int)$page : "";
            $output->writeln(" - [chunk:{$id}] idx={$idx} score={$score}{$pageTxt}");
        }

        $output->writeln('');
        $output->writeln('<comment>Chunks cités dans la réponse:</comment> ' . (empty($usedIds) ? '(aucun)' : implode(', ', $usedIds)));
        $output->writeln('<comment>Pages citées:</comment> ' . (empty($usedPages) ? '(aucune)' : implode(', ', array_map(fn($p) => "p.$p", $usedPages))));
        $output->writeln('');

        return Command::SUCCESS;
    }
}
