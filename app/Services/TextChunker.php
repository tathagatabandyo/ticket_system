<?php

namespace App\Services;

class TextChunker
{
    public function __construct(
        private readonly int $chunkSize    = 2000,
        private readonly int $chunkOverlap = 100,
    ) {}

    /**
     * Split text into overlapping chunks.
     *
     * @return array<int, array{content: string, index: int, metadata: array}>
     */
    public function chunk(string $text, array $baseMetadata = []): array
    {
        $text   = trim($text);
        $length = mb_strlen($text);

        if ($length === 0) {
            return [];
        }

        $chunks = [];
        $start  = 0;
        $index  = 0;

        while ($start < $length) {
            $end     = min($start + $this->chunkSize, $length);
            $content = mb_substr($text, $start, $end - $start);

            // Try to break at sentence/paragraph boundary
            if ($end < $length) {
                $breakPos = $this->findBreakPoint($content);
                if ($breakPos !== null) {
                    $content = mb_substr($content, 0, $breakPos);
                }
            }

            $chunks[] = [
                'content'  => trim($content),
                'index'    => $index,
                'metadata' => array_merge($baseMetadata, ['chunk_index' => $index]),
            ];

            if ($end >= $length) {
                break;
            }

            // Next chunk starts before the end of this one (overlap)
            $advance = mb_strlen($content) - $this->chunkOverlap;
            $start  += max($advance, 1);
            $index++;
        }

        return array_filter($chunks, fn ($c) => mb_strlen(trim($c['content'])) > 0);
    }

    /**
     * Find a natural break point (paragraph > sentence > word) near the end of the string.
     */
    private function findBreakPoint(string $text): ?int
    {
        // Prefer paragraph break
        $pos = mb_strrpos($text, "\n\n");
        if ($pos !== false && $pos > mb_strlen($text) * 0.5) {
            return $pos;
        }

        // Sentence end
        foreach (['. ', '? ', '! ', ".\n", "?\n", "!\n"] as $needle) {
            $pos = mb_strrpos($text, $needle);
            if ($pos !== false && $pos > mb_strlen($text) * 0.5) {
                return $pos + mb_strlen($needle);
            }
        }

        // Word boundary
        $pos = mb_strrpos($text, ' ');
        if ($pos !== false && $pos > mb_strlen($text) * 0.5) {
            return $pos;
        }

        return null;
    }
}
