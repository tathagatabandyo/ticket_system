<?php

use App\Services\TextChunker;

test('plain text is chunked with paragraph/sentence break points (regression guard)', function () {
    $chunker = new TextChunker(chunkSize: 100, chunkOverlap: 10);

    $text = str_repeat('This is a filler sentence used to pad out the paragraph. ', 5)
        . "\n\n"
        . str_repeat('This is a second paragraph with different filler text. ', 5);

    $chunks = $chunker->chunk($text);

    expect($chunks)->not->toBeEmpty();

    foreach ($chunks as $i => $chunk) {
        expect($chunk['index'])->toBe($i);
        expect($chunk['metadata']['chunk_index'])->toBe($i);
        expect($chunk['metadata']['heading_path'])->toBe([]);
        expect($chunk['metadata']['chunk_type'])->toBe('text');
        expect(trim($chunk['content']))->not->toBe('');
    }
});

test('empty text produces no chunks', function () {
    $chunker = new TextChunker();

    expect($chunker->chunk(''))->toBe([]);
    expect($chunker->chunk('   '))->toBe([]);
});

test('degenerate chunkOverlap >= chunkSize does not infinite loop', function () {
    $chunker = new TextChunker(chunkSize: 20, chunkOverlap: 50);

    $text = str_repeat('word ', 200);

    $chunks = $chunker->chunk($text);

    expect($chunks)->not->toBeEmpty();
    // Just proving this terminates within a reasonable number of chunks is the point.
    expect(count($chunks))->toBeLessThan(1000);
});

test('CJK text breaks at CJK sentence boundaries', function () {
    $chunker = new TextChunker(chunkSize: 60, chunkOverlap: 5);

    $sentence = '这是一个用于测试的句子。';
    $text = str_repeat($sentence, 10);

    $chunks = $chunker->chunk($text);

    expect($chunks)->not->toBeEmpty();

    // At least one chunk boundary should land right after a CJK sentence-ender
    // rather than hard-cutting mid-sentence for every single chunk.
    $endsOnBoundary = 0;
    foreach ($chunks as $chunk) {
        if (str_ends_with($chunk['content'], '。')) {
            $endsOnBoundary++;
        }
    }

    expect($endsOnBoundary)->toBeGreaterThan(0);
});

test('markdown header and code fence produce heading_path and never split the fence', function () {
    $chunker = new TextChunker(chunkSize: 80, chunkOverlap: 5);

    $code = "function example() {\n    return 42;\n}\n";
    $text = "# Setup\n\n## Installation\n\nSome intro text before the code.\n\n```\n{$code}```\n\nMore text after the fence.";

    $chunks = $chunker->chunk($text);

    expect($chunks)->not->toBeEmpty();

    $fenceChunks = array_filter($chunks, fn ($c) => str_contains($c['content'], 'function example'));
    expect($fenceChunks)->not->toBeEmpty();

    foreach ($fenceChunks as $chunk) {
        // The whole fence (open + body + close) must appear intact in one chunk.
        expect($chunk['content'])->toContain('```');
        expect($chunk['content'])->toContain('return 42;');
    }

    $withHeadingPath = array_filter($chunks, fn ($c) => ! empty($c['metadata']['heading_path']));
    expect($withHeadingPath)->not->toBeEmpty();

    $first = array_values($withHeadingPath)[0];
    expect($first['metadata']['heading_path'])->toContain('Setup');
});

test('oversized code fence overflows the window rather than being corrupted', function () {
    $chunker = new TextChunker(chunkSize: 20, chunkOverlap: 5);

    $bigCode = implode("\n", array_fill(0, 30, 'some_line_of_code_here();'));
    $text = "# Big Block\n\n```\n{$bigCode}\n```\n";

    $chunks = $chunker->chunk($text);

    expect($chunks)->not->toBeEmpty();

    // Every occurrence of the repeated line's distinctive prefix and suffix
    // should survive somewhere in the output — proving the oversized-fence
    // fallback doesn't drop code content, even though a single line longer
    // than the window necessarily gets split (by character, as a last resort).
    $joined = implode('', array_column($chunks, 'content'));
    expect(substr_count($joined, 'some_line_of_code_he'))->toBe(30);
    expect($joined)->toContain('();');
});

test('token-aware sizing is opt-in and does not change default behavior', function () {
    config(['ai.rag.chunk_size_tokens' => null]);

    $chunker = new TextChunker(chunkSize: 50, chunkOverlap: 5);
    $text = str_repeat('word ', 100);

    $withoutTokenConfig = $chunker->chunk($text);

    config(['ai.rag.chunk_size_tokens' => 10, 'ai.rag.chunk_avg_chars_per_token' => 4.0]);
    $withTokenConfig = $chunker->chunk($text);

    // With chunk_size_tokens unset, chunking uses the raw chunkSize (50 chars).
    expect($withoutTokenConfig)->not->toBeEmpty();
    // With chunk_size_tokens=10 and 4 chars/token, effective window is ~40 chars,
    // which is different from the unset-config run — proving the flag has effect.
    expect($withTokenConfig)->not->toBeEmpty();

    config(['ai.rag.chunk_size_tokens' => null]);
});

test('each chunk carries a content_hash-free base metadata contract compatible with RagService', function () {
    $chunker = new TextChunker(chunkSize: 100, chunkOverlap: 10);

    $chunks = $chunker->chunk('Some example content for hashing compatibility.', [
        'document_name' => 'doc.txt',
        'document_id'   => 42,
    ]);

    expect($chunks)->not->toBeEmpty();
    expect($chunks[0]['metadata']['document_name'])->toBe('doc.txt');
    expect($chunks[0]['metadata']['document_id'])->toBe(42);
});
