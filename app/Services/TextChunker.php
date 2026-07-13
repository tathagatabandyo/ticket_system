<?php

namespace App\Services;

class TextChunker
{
    /**
     * Safety cap: a single chunk (e.g. one holding an oversized code fence or
     * table) is never allowed to grow past this multiple of chunkSize, even
     * if that means splitting an "atomic" block as a last resort.
     */
    private const MAX_OVERFLOW_MULTIPLIER = 2;

    /** Fraction of atomic-block characters that must be CJK to treat a window as CJK-dense. */
    private const CJK_DENSITY_THRESHOLD = 0.3;

    private const CJK_PATTERN = '/[\x{4E00}-\x{9FFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7A3}]/u';

    public function __construct(
        private readonly int $chunkSize    = 2000,
        private readonly int $chunkOverlap = 100,
    ) {}

    /**
     * Split text into overlapping chunks, preferring natural boundaries
     * (markdown structure, sentence/paragraph breaks, CJK punctuation) over
     * hard character cuts wherever possible.
     *
     * @return array<int, array{content: string, index: int, metadata: array}>
     */
    public function chunk(string $text, array $baseMetadata = []): array
    {
        $text = trim($text);

        if (mb_strlen($text) === 0) {
            return [];
        }

        $isMarkdown = $this->looksLikeMarkdown($text);
        $windowSize = $this->resolveWindowSize($text);

        $blocks = $isMarkdown ? $this->splitIntoMarkdownBlocks($text) : [['text' => $text, 'heading_path' => []]];

        $chunks = [];
        $index = 0;

        foreach ($blocks as $block) {
            foreach ($this->chunkBlock($block['text'], $windowSize) as $piece) {
                $content = trim($piece['text']);
                if (mb_strlen($content) === 0) {
                    continue;
                }

                $chunks[] = [
                    'content'  => $content,
                    'index'    => $index,
                    'metadata' => array_merge($baseMetadata, [
                        'chunk_index'  => $index,
                        'heading_path' => $block['heading_path'],
                        'chunk_type'   => $piece['type'],
                    ]),
                ];

                $index++;
            }
        }

        return $chunks;
    }

    /**
     * Resolve the effective character window for this chunk() call. When
     * chunk_size_tokens is configured, estimate an equivalent character
     * budget based on script density; otherwise fall back to the raw
     * character-count chunkSize (today's behavior, zero regression risk).
     */
    private function resolveWindowSize(string $text): int
    {
        $tokenBudget = config('ai.rag.chunk_size_tokens');

        if (! $tokenBudget) {
            return $this->chunkSize;
        }

        $charsPerToken = $this->isCjkDense($text)
            ? 1.5
            : (float) config('ai.rag.chunk_avg_chars_per_token', 4.0);

        return max((int) round($tokenBudget * $charsPerToken), 1);
    }

    private function isCjkDense(string $sample): bool
    {
        $len = mb_strlen($sample);
        if ($len === 0) {
            return false;
        }

        $cjkCount = preg_match_all(self::CJK_PATTERN, $sample);

        return ($cjkCount / $len) >= self::CJK_DENSITY_THRESHOLD;
    }

    // ─── Markdown structure awareness ──────────────────────────────────────────

    private function looksLikeMarkdown(string $text): bool
    {
        return (bool) preg_match('/^#{1,6}\s/m', $text) || (bool) preg_match('/^```/m', $text);
    }

    /**
     * Walk the text top to bottom, splitting it into blocks along ATX header
     * boundaries while keeping fenced code blocks and markdown tables atomic
     * (never split mid-fence / mid-table). Each block carries the heading
     * hierarchy active at that point in the document.
     *
     * @return array<int, array{text: string, heading_path: array<int, string>, type?: string}>
     */
    private function splitIntoMarkdownBlocks(string $text): array
    {
        $lines = explode("\n", $text);
        $blocks = [];
        $headingStack = []; // level => title
        $current = [];
        $inFence = false;

        $flush = function () use (&$current, &$blocks, &$headingStack) {
            if (empty($current)) {
                return;
            }
            $blocks[] = [
                'text'         => implode("\n", $current),
                'heading_path' => array_values($headingStack),
            ];
            $current = [];
        };

        foreach ($lines as $line) {
            if (preg_match('/^```/', $line)) {
                $inFence = ! $inFence;
                $current[] = $line;
                continue;
            }

            if ($inFence) {
                $current[] = $line;
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m)) {
                $flush();
                $headingStack = self::pushHeading($headingStack, mb_strlen($m[1]), trim($m[2]));
                $current[] = $line;
                continue;
            }

            $current[] = $line;
        }

        $flush();

        return array_values(array_filter($blocks, fn ($b) => trim($b['text']) !== ''));
    }

    /**
     * Push a heading onto the level=>title stack, dropping any deeper or
     * equal-level headings first (e.g. entering an H2 clears a prior H2/H3).
     *
     * @param  array<int, string>  $headingStack
     * @return array<int, string>
     */
    private static function pushHeading(array $headingStack, int $level, string $title): array
    {
        foreach (array_keys($headingStack) as $lvl) {
            if ($lvl >= $level) {
                unset($headingStack[$lvl]);
            }
        }

        $headingStack[$level] = $title;
        ksort($headingStack);

        return $headingStack;
    }

    /**
     * Type precedence when multiple atoms of different types are packed
     * into the same piece: code/table content is the more useful signal to
     * surface downstream (e.g. for citation display or retrieval boosting),
     * so it wins over plain text even when a piece is a mix of both.
     */
    private const TYPE_PRECEDENCE = ['code', 'table', 'text'];

    /**
     * Split a single block's text into chunk-sized pieces, keeping fenced
     * code and markdown tables atomic unless they exceed the overflow cap.
     *
     * @return array<int, array{text: string, type: string}>
     */
    private function chunkBlock(string $text, int $windowSize): array
    {
        $atoms = $this->splitIntoAtoms($text);

        $pieces = [];
        $current = '';
        $currentTypes = [];

        foreach ($atoms as $atom) {
            $atomLen = mb_strlen($atom['text']);
            $maxAtomLen = $windowSize * self::MAX_OVERFLOW_MULTIPLIER;

            if ($atomLen > $maxAtomLen) {
                // Even an atomic block is too large — flush what we have and
                // hard-split the oversized atom by line as a last resort.
                if ($current !== '') {
                    $pieces[] = ['text' => $current, 'type' => self::resolveType($currentTypes)];
                    $current = '';
                    $currentTypes = [];
                }
                foreach ($this->hardSplitByCharacterWindow($atom['text'], $windowSize) as $piece) {
                    $pieces[] = ['text' => $piece, 'type' => $atom['type']];
                }
                continue;
            }

            if ($current === '') {
                $current = $atom['text'];
                $currentTypes = [$atom['type']];
                continue;
            }

            if (mb_strlen($current) + mb_strlen($atom['text']) <= $windowSize) {
                $current .= "\n" . $atom['text'];
                $currentTypes[] = $atom['type'];
                continue;
            }

            // Adding this atom would exceed the window — try to break the
            // current buffer at a natural point before starting a new piece.
            $pieces[] = ['text' => $current, 'type' => self::resolveType($currentTypes)];
            $current = $atom['text'];
            $currentTypes = [$atom['type']];
        }

        if ($current !== '') {
            $pieces[] = ['text' => $current, 'type' => self::resolveType($currentTypes)];
        }

        // Apply overlap + natural break-point refinement to every piece that
        // isn't already a small atomic unit, matching the character-window
        // fallback behavior for plain prose.
        return $this->applyOverlap($pieces, $windowSize);
    }

    /**
     * @param  array<int, string>  $types
     */
    private static function resolveType(array $types): string
    {
        foreach (self::TYPE_PRECEDENCE as $candidate) {
            if (in_array($candidate, $types, true)) {
                return $candidate;
            }
        }

        return 'text';
    }

    /**
     * Break a block's text into "atoms" — units that should never be split:
     * a whole fenced code block, a whole markdown table, or (for everything
     * else) individual paragraphs.
     *
     * @return array<int, array{text: string, type: string}>
     */
    private function splitIntoAtoms(string $text): array
    {
        $atoms = [];
        $buffer = [];
        $inFence = false;
        $inTable = false;

        foreach (explode("\n", $text) as $line) {
            $this->consumeAtomLine($line, $atoms, $buffer, $inFence, $inTable);
        }

        $finalType = 'text';
        if ($inFence) {
            $finalType = 'code';
        } elseif ($inTable) {
            $finalType = 'table';
        }

        $this->flushAtomBuffer($atoms, $buffer, $finalType);

        return array_values(array_filter($atoms, fn ($a) => trim($a['text']) !== ''));
    }

    /**
     * Process one line while walking a block for splitIntoAtoms(), mutating
     * the accumulator state in place.
     *
     * @param  array<int, array{text: string, type: string}>  $atoms
     * @param  array<int, string>  $buffer
     */
    private function consumeAtomLine(string $line, array &$atoms, array &$buffer, bool &$inFence, bool &$inTable): void
    {
        if (preg_match('/^```/', $line)) {
            if (! $inFence) {
                $this->flushAtomBuffer($atoms, $buffer, 'text');
            }
            $buffer[] = $line;
            $inFence = ! $inFence;
            if (! $inFence) {
                $this->flushAtomBuffer($atoms, $buffer, 'code');
            }

            return;
        }

        if ($inFence) {
            $buffer[] = $line;

            return;
        }

        if ($this->looksLikeTableRow($line)) {
            if (! $inTable) {
                $this->flushAtomBuffer($atoms, $buffer, 'text');
                $inTable = true;
            }
            $buffer[] = $line;

            return;
        }

        if ($inTable) {
            $this->flushAtomBuffer($atoms, $buffer, 'table');
            $inTable = false;
        }

        if (trim($line) === '') {
            $this->flushAtomBuffer($atoms, $buffer, 'text');
        } else {
            $buffer[] = $line;
        }
    }

    private function looksLikeTableRow(string $line): bool
    {
        return (bool) preg_match('/^\s*\|.*\|\s*$/', $line)
            || (bool) preg_match('/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/', $line);
    }

    /**
     * Move the buffered lines into $atoms as a single atom of the given
     * type, then clear the buffer.
     *
     * @param  array<int, array{text: string, type: string}>  $atoms
     * @param  array<int, string>  $buffer
     */
    private function flushAtomBuffer(array &$atoms, array &$buffer, string $type): void
    {
        if (! empty($buffer)) {
            $atoms[] = ['text' => implode("\n", $buffer), 'type' => $type];
            $buffer = [];
        }
    }

    /**
     * Last-resort hard split for a single atom that's too large even for the
     * overflow cap — split by line so we never cut mid-character on multibyte
     * input, then group lines back up to the window size.
     *
     * @return array<int, string>
     */
    private function hardSplitByCharacterWindow(string $atom, int $windowSize): array
    {
        $pieces = [];
        $current = '';

        foreach (explode("\n", $atom) as $line) {
            // A single line longer than the window can't be grouped at all —
            // split it by character so no content is silently lost to a
            // later mid-word cut.
            foreach ($this->splitLineToWindow($line, $windowSize) as $lineChunk) {
                if ($current === '') {
                    $current = $lineChunk;
                    continue;
                }

                if (mb_strlen($current) + 1 + mb_strlen($lineChunk) <= $windowSize) {
                    $current .= "\n" . $lineChunk;
                    continue;
                }

                $pieces[] = $current;
                $current = $lineChunk;
            }
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    /**
     * Split a single line into windowSize-sized pieces by character, for the
     * (rare) case where one line alone exceeds the chunk window.
     *
     * @return array<int, string>
     */
    private function splitLineToWindow(string $line, int $windowSize): array
    {
        if (mb_strlen($line) <= $windowSize) {
            return [$line];
        }

        $pieces = [];
        $length = mb_strlen($line);

        for ($start = 0; $start < $length; $start += $windowSize) {
            $pieces[] = mb_substr($line, $start, $windowSize);
        }

        return $pieces;
    }

    /**
     * For pieces that are plain prose (not already small atomic table/code
     * blocks), apply the paragraph/sentence/word break-point + overlap logic
     * so long prose runs still get natural, overlapping chunk boundaries
     * rather than one giant chunk per paragraph group.
     *
     * @param  array<int, array{text: string, type: string}>  $pieces
     * @return array<int, array{text: string, type: string}>
     */
    private function applyOverlap(array $pieces, int $windowSize): array
    {
        $result = [];

        foreach ($pieces as $piece) {
            if (mb_strlen($piece['text']) <= $windowSize) {
                $result[] = $piece;
                continue;
            }

            // Piece is larger than the window (e.g. several paragraphs that
            // fit the "don't exceed window" check individually but were
            // concatenated) — re-chunk it with the classic sliding window.
            foreach ($this->slidingWindowChunk($piece['text'], $windowSize) as $sub) {
                $result[] = ['text' => $sub, 'type' => $piece['type']];
            }
        }

        return $result;
    }

    /**
     * Classic sliding-window chunking with overlap and a natural break-point
     * search (paragraph > CJK/ASCII sentence end > word boundary).
     *
     * @return array<int, string>
     */
    private function slidingWindowChunk(string $text, int $windowSize): array
    {
        $length = mb_strlen($text);
        $chunks = [];
        $start = 0;

        while ($start < $length) {
            $end = min($start + $windowSize, $length);
            $content = mb_substr($text, $start, $end - $start);

            if ($end < $length) {
                $breakPos = $this->findBreakPoint($content);
                if ($breakPos !== null) {
                    $content = mb_substr($content, 0, $breakPos);
                }
            }

            $chunks[] = $content;

            if ($end >= $length) {
                break;
            }

            $advance = mb_strlen($content) - $this->chunkOverlap;
            $start += max($advance, 1);
        }

        return $chunks;
    }

    /**
     * Find a natural break point (paragraph > sentence > word) near the end
     * of the string. CJK-dense windows relax the "must be in the back half"
     * requirement, since CJK sentences are often much shorter than the
     * window and would otherwise almost always get hard-cut.
     */
    private function findBreakPoint(string $text): ?int
    {
        $len = mb_strlen($text);
        $minPos = $this->isCjkDense($text) ? $len * 0.2 : $len * 0.5;

        $breakPos = null;

        // Prefer paragraph break
        $pos = mb_strrpos($text, "\n\n");
        if ($pos !== false && $pos > $minPos) {
            $breakPos = $pos;
        }

        // Sentence end — ASCII and CJK enders
        if ($breakPos === null) {
            $breakPos = $this->findSentenceEnd($text, $minPos);
        }

        // Word boundary
        if ($breakPos === null) {
            $pos = mb_strrpos($text, ' ');
            if ($pos !== false && $pos > $minPos) {
                $breakPos = $pos;
            }
        }

        return $breakPos;
    }

    private function findSentenceEnd(string $text, float $minPos): ?int
    {
        $enders = ['. ', '? ', '! ', ".\n", "?\n", "!\n", '。', '？', '！', '、'];

        foreach ($enders as $needle) {
            $pos = mb_strrpos($text, $needle);
            if ($pos !== false && $pos > $minPos) {
                return $pos + mb_strlen($needle);
            }
        }

        return null;
    }
}
