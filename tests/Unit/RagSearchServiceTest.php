<?php

use App\Services\RagSearchService;

function callRagSearchPrivate(RagSearchService $service, string $method, ...$args)
{
    $ref = new ReflectionMethod($service, $method);
    $ref->setAccessible(true);

    return $ref->invoke($service, ...$args);
}

test('cosineSimilarity returns 1 for identical vectors and 0 for orthogonal vectors', function () {
    $service = new RagSearchService();

    expect(callRagSearchPrivate($service, 'cosineSimilarity', [1.0, 0.0, 0.0], [1.0, 0.0, 0.0]))->toBe(1.0);
    expect(callRagSearchPrivate($service, 'cosineSimilarity', [1.0, 0.0, 0.0], [0.0, 1.0, 0.0]))->toBe(0.0);
});

test('fuseWithRrf ranks chunks appearing in both lists above chunks appearing in only one', function () {
    $service = new RagSearchService();

    $vectorList = [
        ['id' => 1, 'content' => 'a1'],
        ['id' => 2, 'content' => 'a2'],
        ['id' => 3, 'content' => 'a3'],
    ];
    $fullTextList = [
        ['id' => 3, 'content' => 'b3'],
        ['id' => 1, 'content' => 'b1'],
        ['id' => 4, 'content' => 'b4'],
    ];

    $fused = callRagSearchPrivate($service, 'fuseWithRrf', $vectorList, $fullTextList);
    $topTwoIds = array_slice(array_column($fused, 'id'), 0, 2);
    sort($topTwoIds);

    // ids 1 and 3 each appear in both lists; id 2 and 4 appear in only one.
    expect($topTwoIds)->toBe([1, 3]);
});

test('applyMmr favors a diverse candidate over a near-duplicate of a higher-relevance pick', function () {
    $service = new RagSearchService();

    $candidates = [
        ['id' => 1, 'relevance' => 0.9, 'embedding' => [1.0, 0.0, 0.0], 'content' => 'dup1'],
        ['id' => 2, 'relevance' => 0.89, 'embedding' => [0.99, 0.01, 0.0], 'content' => 'near-identical to dup1'],
        ['id' => 3, 'relevance' => 0.7, 'embedding' => [0.0, 1.0, 0.0], 'content' => 'distinct'],
    ];

    $selected = callRagSearchPrivate($service, 'applyMmr', $candidates, 2);
    $ids = array_column($selected, 'id');

    expect($ids)->toContain(1);
    // The distinct candidate should be preferred over its near-duplicate
    // despite having lower raw relevance, since it adds more diversity.
    expect($ids)->toContain(3);
    expect($ids)->not->toContain(2);
});

test('decodeEmbedding handles both pgvector string literals and plain arrays', function () {
    $service = new RagSearchService();

    expect(callRagSearchPrivate($service, 'decodeEmbedding', '[0.1,0.2,0.3]'))->toBe([0.1, 0.2, 0.3]);
    expect(callRagSearchPrivate($service, 'decodeEmbedding', [0.1, 0.2, 0.3]))->toBe([0.1, 0.2, 0.3]);
    expect(callRagSearchPrivate($service, 'decodeEmbedding', '[]'))->toBe([]);
});
