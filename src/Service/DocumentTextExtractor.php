<?php

namespace App\Service;

use Symfony\Component\Process\Process;

final class DocumentTextExtractor
{
    public function __construct(
        private ?string $allowedBaseDir = null,  // ex: %kernel.project_dir%/var/uploads
        private int $maxFileSizeMb = 40,         // garde-fou
        private int $maxOutputChars = 2_000_000, // garde-fou
        private int $processTimeout = 120        // timeout commandes système
    ) {}

    public function extract(string $absolutePath): string
    {
        $real = realpath($absolutePath);
        if ($real === false || !is_file($real)) {
            throw new \RuntimeException("Fichier introuvable : $absolutePath");
        }

        if ($this->allowedBaseDir !== null) {
            $base = realpath($this->allowedBaseDir);
            if ($base !== false && !str_starts_with($real, $base)) {
                throw new \RuntimeException("Accès fichier interdit.");
            }
        }

        $size = filesize($real);
        if ($size !== false && $size > ($this->maxFileSizeMb * 1024 * 1024)) {
            throw new \RuntimeException("Fichier trop volumineux (> {$this->maxFileSizeMb}MB).");
        }

        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));

        $text = match ($ext) {
            'pdf'   => $this->fromPdfLowMemory($real),
            'pptx'  => $this->fromPptxLowMemory($real),
            'txt'   => (string) file_get_contents($real),
            'jpg', 'jpeg', 'png', 'webp' => $this->fromImageOcr($real),
            'docx'  => $this->fromDocxLowMemory($real),
            'xlsx', 'xls', 'csv' => $this->fromSpreadsheetLowMemory($real),
            default => throw new \RuntimeException("Format non supporté : .$ext"),
        };

        $text = $this->normalize($text);

        // Garde-fou output
        if (mb_strlen($text) > $this->maxOutputChars) {
            $text = mb_substr($text, 0, $this->maxOutputChars) . "\n\n[TRUNCATED]";
        }

        return $text;
    }

    // =======================
    // PDF (Poppler) + OCR fallback
    // =======================

    private function fromPdfLowMemory(string $path): string
    {
        // pdftotext input.pdf - (stdout)
        // -enc UTF-8
        $text = $this->runCommand(
            ['pdftotext', $path, '-', '-enc', 'UTF-8'],
            allowFailure: true // on gère le fallback OCR
        );

        $text = $text ?? '';

        // Si PDF scanné ou vide => OCR fallback
        if (mb_strlen(trim($text)) < 500) {
            $ocr = $this->ocrPdf($path);
            if (trim($ocr) !== '') {
                $text .= "\n\n[OCR]\n" . $ocr;
            }
        }

        return $text;
    }

    private function ocrPdf(string $path): string
    {
           $baseTmp = __DIR__ . '/../../var/tmp'; // adapte selon ton arborescence
    if (!is_dir($baseTmp) && !mkdir($baseTmp, 0777, true) && !is_dir($baseTmp)) {
        throw new \RuntimeException("Impossible de créer var/tmp");
    }

    $tmpDir = $baseTmp . '/pdf_ocr_' . bin2hex(random_bytes(8));
    if (!mkdir($tmpDir, 0777, true) && !is_dir($tmpDir)) {
        throw new \RuntimeException("Impossible de créer le dossier temporaire OCR.");
    }

        try {
            // Convertit en PNG : pdftoppm -png -r 200 input.pdf /tmp/page
            // Génère page-1.png, page-2.png ...
            $this->runCommand(
                ['pdftoppm', '-png', '-r', '200', $path, $tmpDir . '/page'],
                allowFailure: false
            );

            $images = glob($tmpDir . '/*.png') ?: [];
            // Tri stable (page-1.png, page-2.png, etc.)
            natsort($images);

            $text = '';
            $page = 1;

            foreach ($images as $img) {
                $pageText = $this->runCommand(
                    ['tesseract', $img, 'stdout'],
                    allowFailure: true
                ) ?? '';

                $pageText = trim($pageText);

                if ($pageText !== '') {
                    $text .= "[OCR_PAGE {$page}] " . $pageText . "\n";
                }

                @unlink($img);
                $page++;
            }

            return trim($text);
        } finally {
            $this->removeDirRecursive($tmpDir);
        }
    }

    // =======================
    // PPTX low memory (Zip + XML)
    // =======================

    private function fromPptxLowMemory(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Impossible d'ouvrir le PPTX.");
        }

        try {
            $text = '';
            $slides = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
                    $slides[(int)$m[1]] = $name;
                }
            }

            ksort($slides);

            foreach ($slides as $idx => $name) {
                $xml = $zip->getFromName($name);
                if (!$xml) continue;

                preg_match_all('/<a:t[^>]*>(.*?)<\/a:t>/s', $xml, $m);
                $slideText = implode(' ', array_map(
                    fn($s) => html_entity_decode(strip_tags((string)$s), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    $m[1] ?? []
                ));

                $slideText = trim(preg_replace('/\s+/', ' ', $slideText));
                if ($slideText !== '') {
                    $text .= "[SLIDE {$idx}] {$slideText}\n";
                }
            }

            return $text;
        } finally {
            $zip->close();
        }
    }

    // =======================
    // DOCX low memory (Zip + XML)
    // =======================

    private function fromDocxLowMemory(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Impossible d'ouvrir le DOCX.");
        }

        try {
            $xml = $zip->getFromName('word/document.xml') ?: '';
        } finally {
            $zip->close();
        }

        if ($xml === '') {
            return '';
        }

        preg_match_all('/<w:t[^>]*>(.*?)<\/w:t>/s', $xml, $m);
        $text = implode(' ', array_map(
            fn($s) => html_entity_decode(strip_tags((string)$s), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $m[1] ?? []
        ));

        $text = trim(preg_replace('/\s+/', ' ', $text));
        return $text === '' ? '' : "[DOCX] " . $text;
    }

    // =======================
    // Spreadsheet low memory
    // =======================

    private function fromSpreadsheetLowMemory(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($ext === 'csv') {
            $content = file_get_contents($path) ?: '';
            return "[CSV]\n" . $content;
        }

        if ($ext !== 'xlsx') {
            throw new \RuntimeException("Format tableur .$ext non supporté en low-memory. Convertis en .xlsx ou .csv.");
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException("Impossible d'ouvrir le XLSX.");
        }

        try {
            $shared = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXml) {
                preg_match_all('/<t[^>]*>(.*?)<\/t>/s', $sharedXml, $m);
                $shared = array_map(
                    fn($s) => html_entity_decode(strip_tags((string)$s), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    $m[1] ?? []
                );
            }

            $text = "[XLSX]\n";

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) continue;

                $xml = $zip->getFromName($name);
                if (!$xml) continue;

                $text .= "[SHEET {$name}]\n";

                preg_match_all('/<c[^>]*?(?:t="s")?[^>]*>.*?<v>(.*?)<\/v>.*?<\/c>/s', $xml, $cells);

                foreach ($cells[1] ?? [] as $v) {
                    $v = trim((string)$v);
                    if ($v === '') continue;

                    if (ctype_digit($v) && isset($shared[(int)$v])) {
                        $text .= $shared[(int)$v] . " ";
                    } else {
                        $text .= $v . " ";
                    }
                }

                $text .= "\n\n";
            }

            return $text;
        } finally {
            $zip->close();
        }
    }

    // =======================
    // Image OCR (Tesseract)
    // =======================

    private function fromImageOcr(string $path): string
    {
        $out = $this->runCommand(['tesseract', $path, 'stdout'], allowFailure: true);

        if (!$out || trim($out) === '') {
            throw new \RuntimeException('OCR échoué ou tesseract non installé.');
        }

        return "[IMAGE_OCR]\n" . $out;
    }

    // =======================
    // Process runner (centralisé)
    // =======================

   private function runCommand(array $command, bool $allowFailure = false): ?string
{
    $process = new Process($command);
    $process->setTimeout($this->processTimeout);
    $process->run();

    if (!$process->isSuccessful()) {
        if ($allowFailure) {
            return null;
        }

        $cmd = implode(' ', array_map(static fn($p) => (string) $p, $command));
        $err = trim($process->getErrorOutput());
        $out = trim($process->getOutput());
        $code = $process->getExitCode();
        $codeText = $process->getExitCodeText();

        throw new \RuntimeException(
            "Commande échouée: {$cmd}\n" .
            "ExitCode: " . ($code === null ? 'null' : (string)$code) . " ({$codeText})\n" .
            "STDERR: " . ($err !== '' ? $err : '(empty)') . "\n" .
            "STDOUT: " . ($out !== '' ? mb_substr($out, 0, 500) : '(empty)')
        );
    }

    return $process->getOutput();
}


    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) return;

        $items = scandir($dir);
        if ($items === false) return;

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;

            $path = $dir . DIRECTORY_SEPARATOR . $item;

            if (is_dir($path)) {
                $this->removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    // =======================
    // Normalisation (safe)
    // =======================

    private function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim((string)$text);
    }
// Dans App\Service\DocumentTextExtractor

/**
 * Retourne une liste de segments paginés.
 * @return array<int, array{page:int, text:string}>
 */
public function extractPaged(string $absolutePath): array
{
    $real = realpath($absolutePath);
    if ($real === false || !is_file($real)) {
        throw new \RuntimeException("Fichier introuvable : $absolutePath");
    }

    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));

    return match ($ext) {
        'pdf' => $this->fromPdfPaged($real),
        default => [['page' => 1, 'text' => $this->extract($real)]],
    };
}
/**
 * @return array<int, array{page:int, text:string}>
 */
private function fromPdfPaged(string $path): array
{
    $pages = $this->getPdfPageCount($path);
    if ($pages <= 0) {
        return [['page' => 1, 'text' => $this->fromPdfLowMemory($path)]];
    }

    $segments = [];

    for ($p = 1; $p <= $pages; $p++) {
        // Texte de la page p uniquement
        $txt = $this->runCommand(
            ['pdftotext', '-f', (string)$p, '-l', (string)$p, $path, '-', '-enc', 'UTF-8'],
            allowFailure: true
        ) ?? '';

        $txt = trim($txt);

        // Fallback OCR si page vide / scannée
        if (mb_strlen($txt) < 30) {
            $ocr = $this->ocrPdfSinglePage($path, $p);
            $ocr = trim($ocr);
            if ($ocr !== '') {
                $txt = $ocr;
            }
        }

        $txt = $this->normalize($txt);
        if ($txt !== '') {
            $segments[] = ['page' => $p, 'text' => $txt];
        }
    }

    // Si tout est vide, fallback global
    if (!$segments) {
        $segments[] = ['page' => 1, 'text' => $this->fromPdfLowMemory($path)];
    }

    return $segments;
}

private function getPdfPageCount(string $path): int
{
    $out = $this->runCommand(['pdfinfo', $path], allowFailure: true);
    if (!$out) return 0;

    if (preg_match('/^Pages:\s+(\d+)/mi', $out, $m)) {
        return (int)$m[1];
    }

    return 0;
}

private function ocrPdfSinglePage(string $path, int $page): string
{
    $baseTmp = __DIR__ . '/../../var/tmp';
    if (!is_dir($baseTmp) && !mkdir($baseTmp, 0777, true) && !is_dir($baseTmp)) {
        throw new \RuntimeException("Impossible de créer var/tmp");
    }

    $tmpDir = $baseTmp . '/pdf_ocr_' . bin2hex(random_bytes(8));
    if (!mkdir($tmpDir, 0777, true) && !is_dir($tmpDir)) {
        throw new \RuntimeException("Impossible de créer le dossier temporaire OCR.");
    }

    try {
        // Rend uniquement une page en PNG (f/l = page)
        $prefix = $tmpDir . '/page';
        $this->runCommand(
            ['pdftoppm', '-png', '-r', '200', '-f', (string)$page, '-l', (string)$page, $path, $prefix],
            allowFailure: true
        );

        $images = glob($tmpDir . '/*.png') ?: [];
        if (!$images) return '';

        // il n'y a qu'une image
        $img = $images[0];

        $txt = $this->runCommand(['tesseract', $img, 'stdout'], allowFailure: true) ?? '';
        @unlink($img);

        return $txt;
    } finally {
        $this->removeDirRecursive($tmpDir);
    }
}


}
