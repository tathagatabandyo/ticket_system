// ── State ────────────────────────────────────────────────────────────────────
const API        = '/api';
// Use the shared token key from the main ticket system so a single login works across both pages.
const TOKEN_KEY  = 'ticket_system_token';
let token        = localStorage.getItem(TOKEN_KEY) || '';
let agents       = [];
let currentAgent = null;
let documents    = [];
let chatHistory  = [];   // [{role, content, sources?, incomplete?}]
let streaming    = false;
let sources      = [];   // last response sources
let selectedFile = null;
let pollTimer    = null;
let abortController = null;
let availableModels = [];   // [{value, label}] fetched once from /rag/models

// ── Boot ─────────────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    token ? boot() : showLoginGate();
});

async function boot() {
    try {
        await apiFetch('/user');          // validates token
        showApp();
        await loadModels();
        await loadAgents();
    } catch {
        logout();
    }
}

async function loadModels() {
    try {
        const res = await apiFetch('/rag/models');
        availableModels = res.data?.models || [];
    } catch (err) {
        console.error('Failed to load models:', err);
        // Fall back to a safe single default so the selects aren't empty/broken.
        availableModels = [{ value: 'minicpm-v4.6', label: 'minicpm-v4.6' }];
    }
    renderModelOptions();
}

function renderModelOptions() {
    const optionsHtml = availableModels.map(m =>
        `<option value="${escHtml(m.value)}">${escHtml(m.label)}</option>`
    ).join('');
    $('model-select').innerHTML = optionsHtml;
    $('new-agent-model').innerHTML = optionsHtml;
}

// ── Auth ─────────────────────────────────────────────────────────────────────
function showLoginGate(mode = 'login') {
    $('login-gate').style.display = 'flex';
    $('app').style.display        = 'none';
    setLoginMode(mode);
}
function showApp() {
    $('login-gate').style.display = 'none';
    $('app').style.display        = 'flex';
}

function setLoginMode(mode) {
    const isLogin = mode === 'login';
    $('auth-title').textContent     = isLogin ? 'Welcome back' : 'Create account';
    $('auth-subtitle').textContent  = isLogin ? 'Sign in to your RAG Studio workspace'
                                               : 'Start building your knowledge assistant';
    $('btn-auth-submit').textContent= isLogin ? 'Sign in' : 'Create account';
    $('auth-toggle-link').textContent = isLogin ? 'Create account' : 'Sign in';
    $('auth-toggle-text').textContent = isLogin ? "Don't have an account? " : 'Already have an account? ';
    $('name-group').style.display   = isLogin ? 'none' : 'block';
    $('auth-form').dataset.mode     = mode;
    $('auth-error').textContent     = '';
}

$('auth-toggle-link').addEventListener('click', () => {
    setLoginMode($('auth-form').dataset.mode === 'login' ? 'register' : 'login');
});

$('auth-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const mode     = e.target.dataset.mode;
    const email    = $('auth-email').value.trim();
    const password = $('auth-password').value;
    const name     = $('auth-name').value.trim();
    const btn      = $('btn-auth-submit');
    const errEl    = $('auth-error');
    btn.disabled   = true;
    btn.textContent= 'Please wait…';
    errEl.textContent = '';

    try {
        const body = { email, password };
        if (mode === 'register') body.name = name;
        const res = await rawFetch(`${API}/${mode}`, 'POST', body);
        token = res.data?.token;
        if (!token) throw new Error('No token returned');
        localStorage.setItem(TOKEN_KEY, token);
        await boot();
    } catch (err) {
        errEl.textContent = err.message || 'Authentication failed.';
        btn.disabled      = false;
        btn.textContent   = mode === 'login' ? 'Sign in' : 'Create account';
    }
});

function logout() {
    localStorage.removeItem(TOKEN_KEY);
    token = ''; agents = []; currentAgent = null;
    showLoginGate();
}

// ── Agents ───────────────────────────────────────────────────────────────────
async function loadAgents() {
    const res = await apiFetch('/rag/agents');
    agents = res.data?.agents || [];
    renderAgentSelect();
    agents.length > 0 ? selectAgent(agents[0]) : showNoAgent();
}

function renderAgentSelect() {
    $('agent-select').innerHTML = agents.map(a =>
        `<option value="${a.id}">${escHtml(a.name)}</option>`
    ).join('');
}

function selectAgent(agent) {
    currentAgent = agent;
    $('agent-select').value         = agent.id;
    $('model-select').value         = agent.model;
    $('chat-title-main').textContent  = agent.name + ' — Knowledge Assistant';
    chatHistory = []; sources = [];
    renderMessages();
    loadDocuments();
    loadChatHistory();
}

$('model-select').addEventListener('change', async () => {
    if (!currentAgent) return;
    const newModel = $('model-select').value;
    const previousModel = currentAgent.model;
    try {
        const res = await apiFetch(`/rag/agents/${currentAgent.id}`, 'PATCH', { model: newModel });
        const updated = res.data?.agent;
        currentAgent.model = updated.model;
        const i = agents.findIndex(a => a.id === currentAgent.id);
        if (i !== -1) agents[i].model = updated.model;
    } catch (err) {
        alert('Failed to update model: ' + err.message);
        $('model-select').value = previousModel;   // revert UI on failure
    }
});

async function loadChatHistory() {
    if (!currentAgent) return;
    try {
        const res = await apiFetch(`/rag/agents/${currentAgent.id}/chat`);
        chatHistory = res.data?.messages || [];
        renderMessages();
    } catch (err) {
        console.error('Failed to load history:', err);
    }
}

$('agent-select').addEventListener('change', () => {
    const agent = agents.find(a => a.id === +$('agent-select').value);
    if (agent) selectAgent(agent);
});

$('btn-new-agent').addEventListener('click', () => {
    $('new-agent-modal').classList.add('show');
    $('new-agent-name').focus();
});
$('btn-cancel-agent').addEventListener('click', () => $('new-agent-modal').classList.remove('show'));

$('new-agent-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const name  = $('new-agent-name').value.trim();
    const desc  = $('new-agent-desc').value.trim();
    const model = $('new-agent-model').value;
    if (!name) return;
    const btn  = $('btn-create-agent');
    btn.disabled = true;
    try {
        const res      = await apiFetch('/rag/agents', 'POST', { name, description: desc, model });
        const newAgent = res.data?.agent;
        agents.unshift(newAgent);
        renderAgentSelect();
        selectAgent(newAgent);
        $('new-agent-modal').classList.remove('show');
        $('new-agent-name').value = '';
        $('new-agent-desc').value = '';
    } catch (err) {
        alert('Failed to create agent: ' + err.message);
    } finally {
        btn.disabled = false;
    }
});

function showNoAgent() {
    $('chat-container').innerHTML = `
        <div class="no-agent-msg">
            <div class="empty-icon">🤖</div>
            <h3>No agents yet</h3>
            <p>Click "+ New" above to create your first knowledge agent</p>
        </div>`;
}

// ── Documents ─────────────────────────────────────────────────────────────────
async function loadDocuments() {
    if (!currentAgent) return;
    try {
        const res = await apiFetch(`/rag/agents/${currentAgent.id}/documents`);
        documents = res.data?.documents || [];
        renderDocuments();
        updateStats();
    } catch {}
}

function renderDocuments() {
    const list = $('doc-list');
    $('kb-count').textContent = documents.length;

    if (!documents.length) {
        list.innerHTML = '<p style="font-size:12px;color:var(--text-muted);text-align:center;padding:20px 0;">No documents yet. Upload one above!</p>';
        return;
    }

    list.innerHTML = documents.map(doc => {
        const showProgress = doc.status === 'processing' && doc.total_chunks;
        const percent       = showProgress ? Math.min(doc.progress_percent ?? 0, 100) : 0;

        return `
        <div class="doc-item">
            <div class="doc-icon">${fileIcon(doc.file_type)}</div>
            <div class="doc-info">
                <div class="doc-name" title="${escHtml(doc.name)}">${escHtml(doc.name)}</div>
                <div class="doc-meta">${doc.size_human} · ${doc.chunk_count} chunks</div>
                <span class="doc-status ${doc.status}">${doc.status}</span>
                ${showProgress ? `
                <div class="doc-progress">
                    <div class="doc-progress-bar" style="width:${percent}%"></div>
                </div>
                <div class="doc-progress-label">${doc.chunks_processed}/${doc.total_chunks} chunks (${percent}%)</div>
                ` : ''}
            </div>
            <button class="btn-delete-doc" onclick="deleteDocument(${doc.id})">Delete</button>
        </div>`;
    }).join('');
}

function updateStats() {
    $('stat-docs').textContent   = documents.length;
    $('stat-chunks').textContent = documents.reduce((n, d) => n + (d.chunk_count || 0), 0);
}

function fileIcon(t) {
    return ({ pdf:'PDF', csv:'CSV', txt:'TXT', md:'MD', json:'JSON', html:'HTM', docx:'DOC', doc:'DOC' })[t] || 'FILE';
}

// ── Upload ────────────────────────────────────────────────────────────────────
const zone = $('upload-zone');
zone.addEventListener('click', ()          => $('file-input').click());
zone.addEventListener('dragover',  e       => { e.preventDefault(); zone.classList.add('drag-over'); });
zone.addEventListener('dragleave', ()      => zone.classList.remove('drag-over'));
zone.addEventListener('drop',      e       => { e.preventDefault(); zone.classList.remove('drag-over'); if(e.dataTransfer.files[0]) pickFile(e.dataTransfer.files[0]); });
$('file-input').addEventListener('change', () => { if($('file-input').files[0]) pickFile($('file-input').files[0]); });

function pickFile(file) {
    selectedFile = file;
    zone.querySelector('h4').textContent = file.name;
    zone.querySelector('p').textContent  = fmtBytes(file.size);
    $('btn-upload').disabled = !currentAgent;
}

$('btn-upload').addEventListener('click', async () => {
    if (!selectedFile || !currentAgent) return;
    const btn = $('btn-upload');
    btn.disabled = true; btn.textContent = 'Uploading…';

    try {
        const fd = new FormData();
        fd.append('file', selectedFile);
        const res  = await fetch(`${API}/rag/agents/${currentAgent.id}/documents`, {
            method: 'POST',
            headers: { 'Authorization': `Bearer ${token}`, 'Accept': 'application/json' },
            body: fd,
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.message || 'Upload failed');

        const doc = data.data?.document;
        documents.unshift(doc);
        renderDocuments(); updateStats();
        showToast(`"${doc.name}" uploaded — indexing in background…`);
        pollStatus(doc.id);

        selectedFile = null;
        $('file-input').value = '';
        zone.querySelector('h4').textContent = 'Choose a document';
        zone.querySelector('p').textContent  = 'TXT, MD, CSV, JSON, HTML, PDF or DOCX';
    } catch (err) {
        alert('Upload failed: ' + err.message);
    } finally {
        btn.disabled = false; btn.textContent = 'Upload and index';
    }
});

function pollStatus(docId) {
    if (pollTimer) clearInterval(pollTimer);
    pollTimer = setInterval(async () => {
        try {
            const res = await apiFetch(`/rag/agents/${currentAgent.id}/documents/${docId}/status`);
            const doc = res.data?.document;
            const i   = documents.findIndex(d => d.id === docId);
            if (i !== -1) { documents[i] = doc; renderDocuments(); updateStats(); }
            if (doc.status === 'indexed') {
                showToast(`"${doc.name}" indexed with ${doc.chunk_count} chunks ✓`);
                clearInterval(pollTimer);
            } else if (doc.status === 'failed') {
                showToast(`Indexing failed: ${doc.error || 'unknown error'}`);
                clearInterval(pollTimer);
            }
        } catch { clearInterval(pollTimer); }
    }, 3000);
}

async function deleteDocument(docId) {
    if (!confirm('Delete this document and all its chunks?') || !currentAgent) return;
    try {
        await apiFetch(`/rag/agents/${currentAgent.id}/documents/${docId}`, 'DELETE');
        documents = documents.filter(d => d.id !== docId);
        renderDocuments(); updateStats();
    } catch (err) { alert('Delete failed: ' + err.message); }
}

// ── Chat ──────────────────────────────────────────────────────────────────────
$('chat-textarea').addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(); }
});
$('btn-send').addEventListener('click', () => {
    if (streaming) {
        stopGeneration();
    } else {
        sendMessage();
    }
});

async function sendMessage() {
    const msg = $('chat-textarea').value.trim();
    if (!msg || streaming || !currentAgent) return;

    $('chat-textarea').value = '';
    autoResize($('chat-textarea'));

    // Add user turn to local history
    chatHistory.push({ role: 'user', content: msg });
    renderMessages(); scrollBottom();

    streaming = true;
    setSending(true);
    setStatus('Retrieving relevant document chunks and generating an answer…');

    // Placeholder for streaming assistant reply
    const assistantTurn = { role: 'assistant', content: '', sources: [] };
    chatHistory.push(assistantTurn);
    renderMessages();

    abortController = new AbortController();

    try {
        const resp = await fetch(`${API}/rag/agents/${currentAgent.id}/chat`, {
            method: 'POST',
            headers: {
                'Authorization': `Bearer ${token}`,
                'Content-Type':  'application/json',
                'Accept':        'text/event-stream',
                'X-CSRF-TOKEN':  document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            // The backend now fetches prior history automatically from the database!
            body: JSON.stringify({ message: msg }),
            signal: abortController.signal,
        });

        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}));
            throw new Error(err.message || `HTTP ${resp.status}`);
        }

        const reader  = resp.body.getReader();
        const decoder = new TextDecoder();
        let   buf      = '';
        let   curEvt   = '';
        let   dataLines = [];

        while (true) {
            const { value, done } = await reader.read();
            if (done) break;

            buf += decoder.decode(value, { stream: true });
            const lines = buf.split('\n');
            buf = lines.pop(); // keep incomplete line

            for (const line of lines) {
                if (line.startsWith('event: ')) {
                    curEvt = line.slice(7).trim();
                } else if (line.startsWith('data: ')) {
                    dataLines.push(line.slice(6));
                } else if (line.startsWith('data:')) {
                    dataLines.push(line.slice(5)); // no-space variant per SSE spec
                } else if (line === '') {
                    // Blank line = end of this event. Join multi-line data
                    // fields with \n per the SSE spec before parsing.
                    if (dataLines.length) {
                        try {
                            handleSse(curEvt, JSON.parse(dataLines.join('\n')));
                        } catch (e) {
                            console.warn('SSE parse error', e, dataLines.join('\n'));
                        }
                    }
                    dataLines = [];
                    curEvt = '';
                }
            }
        }
    } catch (err) {
        if (err.name === 'AbortError') {
            chatHistory[chatHistory.length - 1].content += '\n_Generation stopped._';
        } else {
            chatHistory[chatHistory.length - 1].content = `⚠ ${err.message}`;
        }
        renderMessages();
    } finally {
        streaming = false;
        abortController = null;
        setSending(false);
        setStatus('');
        scrollBottom();
    }
}

function stopGeneration() {
    abortController?.abort();
}

function handleSse(event, payload) {
    const lastIdx = chatHistory.length - 1;

    switch (event) {
        case 'chunk':
            chatHistory[lastIdx].content += payload.text || '';
            updateStreamBubble(chatHistory[lastIdx].content);
            scrollBottom();
            break;

        case 'sources':
            sources = payload.sources || [];
            chatHistory[lastIdx].sources = sources;
            renderMessages();
            break;

        case 'status':
            setStatus(payload.text || '');
            break;

        case 'error':
            chatHistory[lastIdx].content += `\n⚠ ${payload.text}`;
            renderMessages();
            break;

        case 'done':
            setStatus('');
            break;
    }
}

/** Patch just the last assistant bubble text without full re-render (smoother streaming) */
function updateStreamBubble(content) {
    const bubbles = document.querySelectorAll('.msg.assistant .msg-bubble');
    if (!bubbles.length) return;
    bubbles[bubbles.length - 1].innerHTML = renderMarkdown(content);
}

function renderMessages() {
    const container = $('chat-container');

    if (!chatHistory.length) {
        container.innerHTML = `
            <div class="chat-empty">
                <div class="empty-icon">💬</div>
                <h3>Ask anything about your knowledge base</h3>
                <p>Upload documents on the left, then start a conversation</p>
            </div>`;
        return;
    }

    container.innerHTML = chatHistory.map((msg, i) => {
        if (msg.role === 'user') {
            return `
                <div class="msg user">
                    <div class="msg-avatar">YOU</div>
                    <div class="msg-bubble">${escHtml(msg.content)}</div>
                </div>`;
        }

        const badges = (msg.sources || []).map((s, si) =>
            `<span class="source-badge" onclick="openSource(${i}, ${si})">↗ Source ${s.source_num} · ${escHtml(s.document_name)} · chunk ${s.chunk_index + 1}</span>`
        ).join('');

        let contentHtml;
        if (msg.content) {
            contentHtml = renderMarkdown(msg.content);
        } else {
            contentHtml = `
                <div class="thinking-indicator">
                    Thinking
                    <div class="thinking-dots"><span></span><span></span><span></span></div>
                </div>`;
        }

        return `
            <div class="msg assistant">
                <div class="msg-avatar">AI</div>
                <div class="msg-content">
                    <div class="msg-bubble">${contentHtml}</div>
                    ${msg.incomplete ? '<span class="msg-incomplete-tag">⚠ Response was interrupted</span>' : ''}
                    ${badges ? `<div class="source-badges">${badges}</div>` : ''}
                </div>
            </div>`;
    }).join('');

    scrollBottom();
}

function renderMarkdown(text) {
    if (typeof marked !== 'undefined') {
        text = marked.parse(text);
    } else {
        text = escHtml(text).replace(/\n/g, '<br>');
    }
    
    // replace inline source citations like [Source 1] to make them look clickable/styled
    text = text.replace(/\[(Source \d+)\]/g, '<span class="inline-source-badge">$1</span>');
    return text;
}

$('btn-clear').addEventListener('click', async () => {
    if (!currentAgent || streaming) return;
    await apiFetch(`/rag/agents/${currentAgent.id}/chat`, 'DELETE').catch(() => {});
    chatHistory = []; sources = [];
    renderMessages();
});

// ── Source Panel ──────────────────────────────────────────────────────────────
function openSource(msgIdx, srcIdx) {
    const msg = chatHistory[msgIdx];
    if (!msg || !msg.sources) return;
    const src = msg.sources[srcIdx];
    if (!src) return;
    $('source-doc-name').textContent  = src.document_name;
    $('source-chunk-tag').textContent = `Chunk ${src.chunk_index + 1}`;
    $('source-sim-tag').textContent   = src.similarity ? `Similarity ${Number(src.similarity).toFixed(4)}` : '';
    $('source-content').textContent   = src.content;
    $('source-panel').classList.add('open');
}

$('btn-close-panel').addEventListener('click', () => $('source-panel').classList.remove('open'));
$('btn-open-doc').addEventListener('click',    () => $('source-content').scrollIntoView({ behavior:'smooth' }));

// ── Utilities ─────────────────────────────────────────────────────────────────
async function apiFetch(path, method = 'GET', body = null) {
    const opts = {
        method,
        headers: {
            'Authorization': `Bearer ${token}`,
            'Accept':        'application/json',
            'Content-Type':  'application/json',
        },
    };
    if (body) opts.body = JSON.stringify(body);
    const res  = await fetch(`${API}${path}`, opts);
    const data = await res.json();
    if (!res.ok) throw new Error(data.message || `HTTP ${res.status}`);
    return data;
}

async function rawFetch(url, method, body) {
    const res  = await fetch(url, {
        method,
        headers: { 'Content-Type':'application/json', 'Accept':'application/json' },
        body: JSON.stringify(body),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.message || `HTTP ${res.status}`);
    return data;
}

function $(id)        { return document.getElementById(id); }
function escHtml(str) { return String(str ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function fmtBytes(b)  { return b<1024 ? b+' B' : b<1048576 ? (b/1024).toFixed(1)+' KB' : (b/1048576).toFixed(1)+' MB'; }

function showToast(msg) {
    const t = $('upload-toast');
    t.textContent = msg; t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 5000);
}
function setStatus(msg) {
    const s = $('chat-status');
    s.textContent = msg; s.classList.toggle('show', !!msg);
}
function setSending(on) {
    // While streaming, keep the button enabled so it can be clicked to abort
    // the in-flight generation instead of disabling all interaction.
    $('btn-send').disabled       = false;
    $('btn-send').textContent    = on ? 'Stop' : 'Send';
    $('btn-send').classList.toggle('btn-stop', on);
    $('chat-textarea').disabled  = on;
}
function scrollBottom() {
    const c = $('chat-messages'); c.scrollTop = c.scrollHeight;
}
function autoResize(el) {
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 140) + 'px';
}

$('chat-textarea').addEventListener('input', () => autoResize($('chat-textarea')));
