<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider Names
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the AI providers below should be the
    | default for AI operations when no explicit provider is provided
    | for the operation. This should be any provider defined below.
    |
    */

    'default' => env('AI_DEFAULT_PROVIDER', 'ollama'),
    'default_for_images' => 'gemini',
    'default_for_audio' => 'openai',
    'default_for_transcription' => 'openai',
    'default_for_embeddings' => env('AI_EMBEDDINGS_PROVIDER', 'ollama'),

    /*
    |--------------------------------------------------------------------------
    | Default AI Models
    |--------------------------------------------------------------------------
    */

    'default_model' => env('AI_DEFAULT_MODEL', 'minicpm-v4.6'),
    'default_embedding_model' => env('AI_EMBEDDINGS_MODEL', 'qwen3-embedding:0.6b'),

    /*
    |--------------------------------------------------------------------------
    | Selectable Chat Models (Ollama)
    |--------------------------------------------------------------------------
    |
    | The models a user may pick from in RAG Studio's chat model selector.
    | Keep this in sync with what's actually pulled in Ollama (`ollama list`
    | or `GET /api/tags`). Embedding-only models (e.g. qwen3-embedding) must
    | not appear here — they cannot be used for chat completion.
    |
    */

    'available_models' => [
        ['value' => 'minicpm-v4.6', 'label' => 'minicpm-v4.6', 'provider' => 'ollama'],
        ['value' => 'minimax-m3:cloud', 'label' => 'minimax m3', 'provider' => 'ollama'],
        ['value' => 'kimi-k2.7-code:cloud', 'label' => 'kimi-k2.7 code', 'provider' => 'ollama'],
    ],

    /*
    |--------------------------------------------------------------------------
    | RAG Configuration
    |--------------------------------------------------------------------------
    */

    'rag' => [
        'chunk_size'                => (int) env('RAG_CHUNK_SIZE', 2000),
        'chunk_overlap'             => (int) env('RAG_CHUNK_OVERLAP', 100),
        // When set, chunk size is estimated in tokens instead of raw characters.
        'chunk_size_tokens'         => env('RAG_CHUNK_SIZE_TOKENS') ? (int) env('RAG_CHUNK_SIZE_TOKENS') : null,
        'chunk_avg_chars_per_token' => (float) env('RAG_CHUNK_CHARS_PER_TOKEN', 4.0),
        'top_k'                     => (int) env('RAG_TOP_K', 5),
        'embedding_dimensions'      => (int) env('RAG_EMBEDDING_DIMENSIONS', 1024),
        'max_file_size_mb'          => (int) env('RAG_MAX_FILE_SIZE_MB', 50),

        // Retrieval quality (Postgres full-text + pgvector fusion, pure-PHP MMR —
        // no external reranking API). Both flags can be toggled independently
        // for a quick rollback without a code change.
        'hybrid_search_enabled'     => (bool) env('RAG_HYBRID_SEARCH_ENABLED', true),
        'mmr_enabled'               => (bool) env('RAG_MMR_ENABLED', true),
        'mmr_lambda'                => (float) env('RAG_MMR_LAMBDA', 0.5),
        'rrf_k'                     => (int) env('RAG_RRF_K', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Caching
    |--------------------------------------------------------------------------
    |
    | Below you may configure caching strategies for AI related operations
    | such as embedding generation. You are free to adjust these values
    | based on your application's available caching stores and needs.
    |
    */

    'caching' => [
        'embeddings' => [
            // Caches query-time embeddings only (not ingestion-time chunk
            // embeddings, which are always-unique content). Opt-in.
            'cache'       => (bool) env('RAG_EMBEDDING_CACHE_ENABLED', false),
            'store'       => env('CACHE_STORE', 'database'),
            'ttl_minutes' => (int) env('RAG_EMBEDDING_CACHE_TTL_MINUTES', 360),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers
    |--------------------------------------------------------------------------
    |
    | Below are each of your AI providers defined for this application. Each
    | represents an AI provider and API key combination which can be used
    | to perform tasks like text, image, and audio creation via agents.
    |
    */

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),
        ],

        'azure' => [
            'driver' => 'azure',
            'key' => env('AZURE_OPENAI_API_KEY'),
            'url' => env('AZURE_OPENAI_URL'),
            'api_version' => env('AZURE_OPENAI_API_VERSION', '2025-04-01-preview'),
            'deployment' => env('AZURE_OPENAI_DEPLOYMENT', 'gpt-4o'),
            'embedding_deployment' => env('AZURE_OPENAI_EMBEDDING_DEPLOYMENT', 'text-embedding-3-small'),
            'image_deployment' => env('AZURE_OPENAI_IMAGE_DEPLOYMENT', 'gpt-image-1'),
            'store' => env('AZURE_OPENAI_STORE', true),
        ],

        'bedrock' => [
            'driver' => 'bedrock',
            'region' => env('AWS_BEDROCK_REGION', 'us-east-1'),
            'key' => env('AWS_BEARER_TOKEN_BEDROCK'),
            'access_key_id' => env('AWS_ACCESS_KEY_ID'),
            'secret_access_key' => env('AWS_SECRET_ACCESS_KEY'),
            'session_token' => env('AWS_SESSION_TOKEN'),
            'use_default_credential_provider' => env('AWS_USE_DEFAULT_CREDENTIALS', true),
        ],

        'cohere' => [
            'driver' => 'cohere',
            'key' => env('COHERE_API_KEY'),
        ],

        'deepseek' => [
            'driver' => 'deepseek',
            'key' => env('DEEPSEEK_API_KEY'),
        ],

        'eleven' => [
            'driver' => 'eleven',
            'key' => env('ELEVENLABS_API_KEY'),
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
            'url' => env('GEMINI_URL', 'https://generativelanguage.googleapis.com/v1beta/'),
        ],

        'groq' => [
            'driver' => 'groq',
            'key' => env('GROQ_API_KEY'),
        ],

        'jina' => [
            'driver' => 'jina',
            'key' => env('JINA_API_KEY'),
        ],

        'mistral' => [
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
        ],

        'ollama' => [
            'driver' => 'ollama',
            'key'    => env('OLLAMA_API_KEY', ''),
            'url'    => env('OLLAMA_URL', 'http://localhost:11434'),
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('OPENAI_URL', 'https://api.openai.com/v1'),
            'store' => env('OPENAI_STORE', true),
        ],

        'openai-compatible' => [
            'driver' => 'openai-compatible',
            'url' => env('OPENAI_COMPATIBLE_URL'),
            'key' => env('OPENAI_COMPATIBLE_API_KEY'),
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
        ],

        'voyageai' => [
            'driver' => 'voyageai',
            'key' => env('VOYAGEAI_API_KEY'),
        ],

        'xai' => [
            'driver' => 'xai',
            'key' => env('XAI_API_KEY'),
        ],
    ],

];
