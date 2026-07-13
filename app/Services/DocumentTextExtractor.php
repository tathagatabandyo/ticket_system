<?php

namespace App\Services;

use RuntimeException;
use Smalot\PdfParser\Parser as PdfParser;

class DocumentTextExtractor
{
    /**
     * Extract plain text from a file on disk.
     */
    public function extract(string $path, string $fileType): string
    {
        $ext = strtolower($fileType);

        return match ($ext) {
            'txt', 'md'          => $this->extractPlainText($path),
            'csv'                => $this->extractCsv($path),
            'json'               => $this->extractJson($path),
            'html', 'htm'        => $this->extractHtml($path),
            'pdf'                => $this->extractPdf($path),
            'docx', 'doc'        => $this->extractDocx($path),
            default              => $this->extractPlainText($path),
        };
    }

    private function extractPlainText(string $path): string
    {
        $content = file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException("Cannot read file: {$path}");
        }

        return $content;
    }

    private function extractCsv(string $path): string
    {
        $handle = fopen($path, 'r');

        if (! $handle) {
            throw new RuntimeException("Cannot open CSV file: {$path}");
        }

        $lines = [];
        $headers = null;

        while (($row = fgetcsv($handle)) !== false) {
            if ($headers === null) {
                $headers = $row;
                $lines[] = implode(' | ', $headers);
                continue;
            }
            // Convert each row to "key: value" pairs for better embedding
            $pairs = [];
            foreach ($headers as $i => $header) {
                $value = $row[$i] ?? '';
                if ($value !== '') {
                    $pairs[] = "{$header}: {$value}";
                }
            }
            $lines[] = implode(', ', $pairs);
        }

        fclose($handle);

        return implode("\n", $lines);
    }

    private function extractJson(string $path): string
    {
        $content = file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException("Cannot read JSON file: {$path}");
        }

        $data = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $content; // fall back to raw text
        }

        return $this->jsonToText($data);
    }

    private function jsonToText(mixed $data): string
    {
        if (is_string($data)) {
            return $data;
        }

        if (is_array($data)) {
            $parts = [];
            foreach ($data as $key => $value) {
                $prefix = is_string($key) ? "{$key}: " : '';
                $parts[] = $prefix . $this->jsonToText($value);
            }

            return implode("\n", $parts);
        }

        return (string) $data;
    }

    private function extractHtml(string $path): string
    {
        $content = file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException("Cannot read HTML file: {$path}");
        }

        // Remove <script>/<style> element CONTENT first — strip_tags() only
        // removes the tags themselves and would otherwise leak JS/CSS text
        // into the extracted content.
        $content = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $content);
        $content = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $content);

        // Strip remaining HTML tags while preserving text
        $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Collapse excess whitespace
        return preg_replace('/\s{3,}/', "\n\n", $text);
    }

    private function extractPdf(string $path): string
    {
        // Prefer pdftotext (poppler) — it correctly preserves word spacing and layout.
        // smalot/pdfparser concatenates words without spaces ("BusibudSolutionsPvtLtd").
        $pdftotextBin = $this->findPdftotext();

        if ($pdftotextBin) {
            $escapedPath = escapeshellarg($path);
            $text = shell_exec("{$pdftotextBin} -layout -nopgbrk {$escapedPath} -");

            if (!empty(trim($text ?? ''))) {
                return $this->cleanPdfText($text);
            }
        }

        // Fallback: smalot/pdfparser
        $parser = new PdfParser;
        $pdf    = $parser->parseFile($path);
        $text   = $pdf->getText();

        if (empty(trim($text))) {
            throw new RuntimeException('PDF appears to be scanned/image-only and cannot be extracted as text.');
        }

        return $text;
    }

    /**
     * Find the pdftotext binary (poppler), checking common locations.
     */
    private function findPdftotext(): ?string
    {
        $candidates = [
            '/opt/homebrew/bin/pdftotext',  // macOS Apple Silicon
            '/usr/local/bin/pdftotext',     // macOS Intel / Linux
            '/usr/bin/pdftotext',           // Ubuntu/Debian
        ];

        foreach ($candidates as $bin) {
            if (is_executable($bin)) {
                return $bin;
            }
        }

        // Last resort: ask the shell
        $fromPath = trim(shell_exec('which pdftotext 2>/dev/null') ?? '');

        return ($fromPath && is_executable($fromPath)) ? $fromPath : null;
    }

    /**
     * Normalise the raw pdftotext output into clean, readable text.
     */
    private function cleanPdfText(string $text): string
    {
        // Normalise Windows-style line endings
        $text = str_replace("\r\n", "\n", $text);
        $text = str_replace("\r",   "\n", $text);

        // Collapse runs of 4+ blank lines into exactly two (paragraph break)
        $text = preg_replace('/\n{4,}/', "\n\n", $text);

        // Remove trailing whitespace from every line
        $text = implode("\n", array_map('rtrim', explode("\n", $text)));

        return trim($text);
    }

    private function extractDocx(string $path): string
    {
        $phpWord  = \PhpOffice\PhpWord\IOFactory::load($path);
        $sections = $phpWord->getSections();
        $parts    = [];

        foreach ($sections as $section) {
            foreach ($section->getElements() as $element) {
                $parts[] = $this->extractTextFromDocxElement($element);
            }
        }

        return implode("\n", array_filter($parts, fn ($p) => trim($p) !== ''));
    }

    /**
     * Extract plain text from a single PhpWord element, recursing into
     * TextRun sub-elements. Several PhpWord element getText() methods are
     * NOT reliably typed as `string`: PreserveText::getText() can return
     * null|array|string, and Field::getText()/Title::getText() can return
     * a nested TextRun OBJECT instead of a string. Calling implode()/string
     * casts on those return values directly throws "Array to string
     * conversion" or a fatal "Object could not be converted to string" —
     * every leaf value is explicitly normalized to a string here instead.
     */
    private function extractTextFromDocxElement(mixed $element): string
    {
        if ($element instanceof \PhpOffice\PhpWord\Element\TextRun) {
            $parts = array_map(
                fn ($sub) => $this->extractTextFromDocxElement($sub),
                $element->getElements()
            );

            return implode('', array_filter($parts, fn ($p) => trim($p) !== ''));
        }

        if (! method_exists($element, 'getText')) {
            return '';
        }

        return $this->normalizeDocxText($element->getText());
    }

    /**
     * Normalize any getText() return shape (string, null, array, or a
     * nested PhpWord element/TextRun object) down to a plain string.
     */
    private function normalizeDocxText(mixed $text): string
    {
        return match (true) {
            $text === null   => '',
            is_array($text)  => implode('', array_map(fn ($v) => $this->normalizeDocxText($v), $text)),
            is_object($text) => $this->extractTextFromDocxElement($text),
            default          => (string) $text,
        };
    }
}
