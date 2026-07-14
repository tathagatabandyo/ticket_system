<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>RAG Studio — Laravel AI Workspace</title>
    <meta name="description" content="Turn your documents into a private knowledge assistant powered locally by Ollama.">

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="/css/rag-studio.css">
</head>
<body>

<!-- ── Login Gate ──────────────────────────────────────────────────────────── -->
<div id="login-gate" style="display:none;">
    <div class="login-card">
        <div class="login-logo">
            <div class="logo-icon">R</div>
            <div>
                <h1>RAG Studio</h1>
                <p class="badge">LARAVEL AI WORKSPACE</p>
            </div>
        </div>

        <h2 id="auth-title">Welcome back</h2>
        <p class="subtitle" id="auth-subtitle">Sign in to your RAG Studio workspace</p>

        <form id="auth-form" data-mode="login">
            <div class="form-group" id="name-group" style="display:none;">
                <label for="auth-name">Full Name</label>
                <input type="text" id="auth-name" placeholder="Your name" autocomplete="name">
            </div>
            <div class="form-group">
                <label for="auth-email">Email</label>
                <input type="email" id="auth-email" placeholder="you@example.com" required autocomplete="email">
            </div>
            <div class="form-group">
                <label for="auth-password">Password</label>
                <input type="password" id="auth-password" placeholder="••••••••" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn-primary" id="btn-auth-submit">Sign in</button>
            <p class="error-msg" id="auth-error"></p>
        </form>

        <p class="login-toggle">
            <span id="auth-toggle-text">Don't have an account? </span>
            <a id="auth-toggle-link">Create account</a>
        </p>
    </div>
</div>

<!-- ── Main App ────────────────────────────────────────────────────────────── -->
<div id="app" style="display:none;">

    <!-- ── Sidebar ──────────────────────────────────────────────────────────── -->
    <aside class="sidebar">
        <div class="sidebar-header">
            <div class="brand">
                <div class="brand-icon">R</div>
                <div class="brand-text">
                    <h2>RAG Studio</h2>
                    <span class="badge">LARAVEL AI WORKSPACE</span>
                </div>
            </div>
            <p class="sidebar-desc">
                Turn your documents into a private knowledge assistant powered locally by Ollama.
            </p>

            <!-- Agent Selector -->
            <div class="agent-selector">
                <div class="agent-selector-row">
                    <select id="agent-select" class="agent-select">
                        <option value="">— Select Agent —</option>
                    </select>
                    <button id="btn-new-agent" class="btn-new-agent">+ New</button>
                </div>
            </div>
        </div>

        <!-- Stats -->
        <div class="stats-row">
            <div class="stat-item">
                <div class="stat-value" id="stat-docs">0</div>
                <div class="stat-label">Documents</div>
            </div>
            <div class="stat-item">
                <div class="stat-value" id="stat-chunks">0</div>
                <div class="stat-label">Indexed chunks</div>
            </div>
        </div>

        <!-- Upload Zone -->
        <div class="upload-section">
            <div class="upload-header">
                <h3>Add knowledge</h3>
                <span>50 MB max</span>
            </div>

            <div id="upload-zone" class="upload-zone">
                <div class="upload-icon">📤</div>
                <h4>Choose a document</h4>
                <p>TXT, MD, CSV, JSON, HTML, PDF or DOCX</p>
            </div>
            <input type="file" id="file-input" accept=".txt,.md,.csv,.json,.html,.htm,.pdf,.docx,.doc">

            <p class="upload-hint">
                Your document is split into semantic chunks and indexed with local embeddings.
            </p>

            <div id="upload-toast" class="toast"></div>

            <button id="btn-upload" class="btn-upload" disabled>Upload and index</button>
        </div>

        <!-- Knowledge Base List -->
        <div class="kb-section">
            <div class="kb-header">
                <h3>Knowledge base</h3>
                <span class="kb-count" id="kb-count">0</span>
            </div>
            <div id="doc-list"></div>
        </div>

        <!-- Footer -->
        <div class="sidebar-footer">
            <div class="ollama-status">
                <span class="status-dot"></span>
                <span>Local-first inference with Ollama</span>
            </div>
        </div>
    </aside>

    <!-- ── Chat Panel ────────────────────────────────────────────────────────── -->
    <main class="chat-panel">
        <!-- Top bar -->
        <header class="chat-topbar">
            <div class="chat-topbar-left">
                <div class="ai-avatar">AI</div>
                <div class="chat-title">
                    <h2 id="chat-title-main">Knowledge Assistant</h2>
                    <p>Grounded answers with document-level citations</p>
                </div>
            </div>
            <div class="chat-topbar-right">
                <div class="model-badge">
                    <span class="dot"></span>
                    <select id="model-select" class="model-select" aria-label="Chat model"></select>
                </div>
                <button id="btn-clear" class="btn-clear">Clear</button>
            </div>
        </header>

        <!-- Messages -->
        <div id="chat-messages" class="chat-messages">
            <div id="chat-container" style="display:contents;"></div>
        </div>

        <!-- Status bar -->
        <div id="chat-status" class="chat-status"></div>

        <!-- Input -->
        <div class="chat-input-area">
            <div class="input-row">
                <div class="input-wrapper">
                    <textarea
                        id="chat-textarea"
                        class="chat-textarea"
                        placeholder="Ask anything about your knowledge base..."
                        rows="1"
                    ></textarea>
                </div>
                <button id="btn-send" class="btn-send">Send</button>
            </div>
            <p class="chat-hint">Enter to send · Shift + Enter for a new line</p>
        </div>
    </main>

    <!-- ── Source Side Panel ──────────────────────────────────────────────────── -->
    <aside id="source-panel" class="source-panel">
        <div class="source-panel-header">
            <h3>RETRIEVED EVIDENCE</h3>
            <button id="btn-close-panel" class="btn-close-panel">×</button>
        </div>

        <div class="source-panel-doc">
            <h2 id="source-doc-name">—</h2>
            <div class="source-panel-meta">
                <span class="source-tag chunk" id="source-chunk-tag">Chunk 1</span>
                <span class="source-tag sim"   id="source-sim-tag">Similarity —</span>
            </div>
        </div>

        <div class="source-panel-body">
            <p class="source-section-label">EXACT RETRIEVED TEXT</p>
            <pre id="source-content" class="source-content"></pre>
        </div>

        <div class="source-panel-footer">
            <p>This is the chunk supplied to the language model.</p>
            <button id="btn-open-doc" class="btn-open-doc">Open full document</button>
        </div>
    </aside>

</div><!-- #app -->

<!-- ── New Agent Modal ────────────────────────────────────────────────────────── -->
<div id="new-agent-modal" class="modal-overlay">
    <div class="modal">
        <h2>Create a new agent</h2>
        <form id="new-agent-form">
            <div class="form-group">
                <label for="new-agent-name">Agent Name *</label>
                <input type="text" id="new-agent-name" placeholder="e.g. Product Docs, Legal Assistant..." required>
            </div>
            <div class="form-group">
                <label for="new-agent-desc">Description (optional)</label>
                <input type="text" id="new-agent-desc" placeholder="What is this agent for?">
            </div>
            <div class="form-group">
                <label for="new-agent-model">Model</label>
                <select id="new-agent-model" class="model-select-modal"></select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" id="btn-cancel-agent">Cancel</button>
                <button type="submit" class="btn-primary" id="btn-create-agent" style="width:auto;padding:9px 24px;">
                    Create Agent
                </button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<script src="/js/rag-studio.js"></script>
</body>
</html>
