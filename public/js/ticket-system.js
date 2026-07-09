const state = {
    token: localStorage.getItem('ticket_system_token'),
    user: JSON.parse(localStorage.getItem('ticket_system_user') || 'null'),
    page: 1,
    repliesPage: 1,
    selectedTicketId: null,
};

const els = {
    alertBox: document.getElementById('alertBox'),
    authView: document.getElementById('authView'),
    appView: document.getElementById('appView'),
    currentUserLabel: document.getElementById('currentUserLabel'),
    logoutBtn: document.getElementById('logoutBtn'),
    loginForm: document.getElementById('loginForm'),
    registerForm: document.getElementById('registerForm'),
    createTicketModal: document.getElementById('createTicketModal'),
    ticketModal: document.getElementById('ticketModal'),
    ticketForm: document.getElementById('ticketForm'),
    searchInput: document.getElementById('searchInput'),
    statusFilter: document.getElementById('statusFilter'),
    perPageSelect: document.getElementById('perPageSelect'),
    refreshBtn: document.getElementById('refreshBtn'),
    ticketTableBody: document.getElementById('ticketTableBody'),
    ticketEmpty: document.getElementById('ticketEmpty'),
    paginationText: document.getElementById('paginationText'),
    prevPageBtn: document.getElementById('prevPageBtn'),
    nextPageBtn: document.getElementById('nextPageBtn'),
    selectedStatus: document.getElementById('selectedStatus'),
    detailTitle: document.getElementById('detailTitle'),
    detailDescription: document.getElementById('detailDescription'),
    statusForm: document.getElementById('statusForm'),
    statusSelect: document.getElementById('statusSelect'),
    replyList: document.getElementById('replyList'),
    replyCount: document.getElementById('replyCount'),
    replyPaginationText: document.getElementById('replyPaginationText'),
    prevReplyPageBtn: document.getElementById('prevReplyPageBtn'),
    nextReplyPageBtn: document.getElementById('nextReplyPageBtn'),
    replyForm: document.getElementById('replyForm'),
};

const modals = {
    createTicket: bootstrap.Modal.getOrCreateInstance(els.createTicketModal),
    ticket: bootstrap.Modal.getOrCreateInstance(els.ticketModal),
};

const ticketStatuses = [
    { value: 'open', label: 'Open' },
    { value: 'pending', label: 'Pending' },
    { value: 'closed', label: 'Closed' },
];

function showAlert(message, type = 'success') {
    els.alertBox.className = `alert alert-${type}`;
    els.alertBox.textContent = message;
    els.alertBox.classList.remove('d-none');
    window.clearTimeout(showAlert.timer);
    showAlert.timer = window.setTimeout(() => els.alertBox.classList.add('d-none'), 4500);
}

function formData(form) {
    return Object.fromEntries(new FormData(form).entries());
}

function formatErrors(errors) {
    if (!errors || Array.isArray(errors)) {
        return '';
    }

    return Object.values(errors).flat().join(' ');
}

async function api(path, options = {}) {
    const headers = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(options.headers || {}),
    };

    if (state.token) {
        headers.Authorization = `Bearer ${state.token}`;
    }

    const response = await fetch(path, {
        ...options,
        headers,
    });
    const payload = await response.json().catch(() => ({}));

    if (response.status === 401) {
        clearSession();
        showAuth();
    }

    if (!response.ok || payload.success === false) {
        const details = formatErrors(payload.errors);
        throw new Error(details || payload.message || 'Request failed.');
    }

    return payload;
}

function saveSession(data) {
    state.token = data.token;
    state.user = data.user;
    localStorage.setItem('ticket_system_token', state.token);
    localStorage.setItem('ticket_system_user', JSON.stringify(state.user));
}

function clearSession() {
    state.token = null;
    state.user = null;
    state.selectedTicketId = null;
    state.repliesPage = 1;
    localStorage.removeItem('ticket_system_token');
    localStorage.removeItem('ticket_system_user');
}

function showAuth() {
    modals.createTicket.hide();
    modals.ticket.hide();
    els.authView.classList.remove('d-none');
    els.appView.classList.add('d-none');
    els.currentUserLabel.classList.add('d-none');
    els.logoutBtn.classList.add('d-none');
}

function showApp() {
    els.authView.classList.add('d-none');
    els.appView.classList.remove('d-none');
    els.currentUserLabel.textContent = state.user ? `${state.user.name} (${state.user.role?.slug || 'user'})` : '';
    els.currentUserLabel.classList.remove('d-none');
    els.logoutBtn.classList.remove('d-none');
    loadTickets();
}

function statusLabel(status) {
    return ticketStatuses.find((ticketStatus) => ticketStatus.value === status)?.label || 'Unknown';
}

function statusOptions(selectedStatus) {
    return ticketStatuses
        .map((ticketStatus) => `
            <option value="${ticketStatus.value}" ${selectedStatus === ticketStatus.value ? 'selected' : ''}>${ticketStatus.label}</option>
        `)
        .join('');
}

function statusBadge(status) {
    const safeStatus = ticketStatuses.some((ticketStatus) => ticketStatus.value === status) ? status : 'secondary';
    return `<span class="badge badge-status-${safeStatus}">${statusLabel(status)}</span>`;
}

function formatDate(value) {
    if (!value) {
        return '-';
    }

    return new Intl.DateTimeFormat(undefined, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(value));
}

async function loadTickets(page = state.page) {
    state.page = page;
    const params = new URLSearchParams({
        page: String(state.page),
        per_page: els.perPageSelect.value,
    });

    if (els.searchInput.value.trim()) {
        params.set('search', els.searchInput.value.trim());
    }

    if (els.statusFilter.value) {
        params.set('status', els.statusFilter.value);
    }

    try {
        const payload = await api(`/api/tickets?${params.toString()}`);
        renderTickets(payload.data.tickets || [], payload.data.pagination || {});
    } catch (error) {
        showAlert(error.message, 'danger');
    }
}

function renderTickets(tickets, pagination) {
    els.ticketTableBody.innerHTML = '';
    els.ticketEmpty.classList.toggle('d-none', tickets.length > 0);

    tickets.forEach((ticket) => {
        const row = document.createElement('tr');
        row.innerHTML = `
            <td>
                <div class="ticket-title fw-semibold text-truncate">${escapeHtml(ticket.title)}</div>
                <div class="ticket-description text-secondary small text-truncate">${escapeHtml(ticket.description)}</div>
            </td>
            <td>
                <select
                    class="form-select form-select-sm ticket-status-select"
                    data-ticket-id="${ticket.id}"
                    data-current-status="${ticket.status}"
                    aria-label="Change status for ${escapeHtml(ticket.title)}"
                >
                    ${statusOptions(ticket.status)}
                </select>
            </td>
            <td>${ticket.replies_count ?? 0}</td>
            <td class="text-nowrap">${formatDate(ticket.created_at)}</td>
            <td class="text-end">
                <button class="btn btn-outline-primary btn-sm" type="button" data-ticket-id="${ticket.id}">View</button>
            </td>
        `;
        row.querySelector('.ticket-status-select').addEventListener('change', handleTableStatusChange);
        row.querySelector('button').addEventListener('click', () => loadTicketDetail(ticket.id));
        els.ticketTableBody.appendChild(row);
    });

    const from = pagination.from || 0;
    const to = pagination.to || 0;
    const total = pagination.total || 0;
    els.paginationText.textContent = total ? `Showing ${from}-${to} of ${total}` : 'No results';
    els.prevPageBtn.disabled = (pagination.current_page || 1) <= 1;
    els.nextPageBtn.disabled = (pagination.current_page || 1) >= (pagination.last_page || 1);
}

async function updateTicketStatus(ticketId, status) {
    return api(`/api/tickets/${ticketId}/status`, {
        method: 'PATCH',
        body: JSON.stringify({ status }),
    });
}

async function handleTableStatusChange(event) {
    const select = event.currentTarget;
    const ticketId = select.dataset.ticketId;
    const previousStatus = select.dataset.currentStatus;
    const status = select.value;

    if (!ticketId || status === previousStatus) {
        return;
    }

    select.disabled = true;

    try {
        const payload = await updateTicketStatus(ticketId, status);
        const ticket = payload.data.ticket;

        select.dataset.currentStatus = ticket.status;
        showAlert(payload.message);

        if (state.selectedTicketId === ticket.id) {
            renderTicketDetail(ticket);
            await loadTicketReplies(ticket.id, state.repliesPage);
        }

        await loadTickets(state.page);
    } catch (error) {
        select.value = previousStatus;
        showAlert(error.message, 'danger');
    } finally {
        select.disabled = false;
    }
}

async function loadTicketDetail(ticketId) {
    try {
        const payload = await api(`/api/tickets/${ticketId}`);
        renderTicketDetail(payload.data.ticket);
        modals.ticket.show();
        await loadTicketReplies(ticketId, 1);
    } catch (error) {
        showAlert(error.message, 'danger');
    }
}

function renderTicketDetail(ticket) {
    state.selectedTicketId = ticket.id;
    els.selectedStatus.className = `badge badge-status-${ticket.status}`;
    els.selectedStatus.textContent = statusLabel(ticket.status);
    els.selectedStatus.classList.remove('d-none');
    els.detailTitle.textContent = ticket.title;
    els.detailDescription.textContent = ticket.description;
    els.statusSelect.value = ticket.status;
    els.replyCount.textContent = `${ticket.replies_count ?? 0} total`;
    els.replyPaginationText.textContent = '';
    els.prevReplyPageBtn.disabled = true;
    els.nextReplyPageBtn.disabled = true;
    els.replyList.innerHTML = '<div class="empty-state border rounded p-3 text-secondary small">Loading replies...</div>';
}

async function loadTicketReplies(ticketId = state.selectedTicketId, page = state.repliesPage) {
    if (!ticketId) {
        return;
    }

    state.repliesPage = page;
    const params = new URLSearchParams({
        page: String(state.repliesPage),
        per_page: '10',
    });

    try {
        const payload = await api(`/api/tickets/${ticketId}/replies?${params.toString()}`);
        renderReplies(payload.data.replies || [], payload.data.pagination || {});
    } catch (error) {
        showAlert(error.message, 'danger');
    }
}

function renderReplies(replies, pagination) {
    els.replyList.innerHTML = '';
    els.replyCount.textContent = `${pagination.total || 0} total`;

    if (!replies.length) {
        els.replyList.innerHTML = '<div class="empty-state border rounded p-3 text-secondary small">No replies yet.</div>';
    } else {
        replies.forEach((reply) => {
            const item = document.createElement('div');
            item.className = 'reply-item';
            item.innerHTML = `
                <div class="d-flex justify-content-between gap-3 mb-1">
                    <strong class="small">${escapeHtml(reply.user?.name || 'User')}</strong>
                    <span class="text-secondary small text-nowrap">${formatDate(reply.created_at)}</span>
                </div>
                <div class="small">${escapeHtml(reply.message)}</div>
            `;
            els.replyList.appendChild(item);
        });
    }

    const from = pagination.from || 0;
    const to = pagination.to || 0;
    const total = pagination.total || 0;
    els.replyPaginationText.textContent = total ? `Showing ${from}-${to} of ${total}` : 'No replies';
    els.prevReplyPageBtn.disabled = (pagination.current_page || 1) <= 1;
    els.nextReplyPageBtn.disabled = (pagination.current_page || 1) >= (pagination.last_page || 1);
}

function resetTicketDetail() {
    state.selectedTicketId = null;
    state.repliesPage = 1;
    els.selectedStatus.classList.add('d-none');
    els.detailTitle.textContent = 'Ticket';
    els.detailDescription.textContent = '';
    els.replyList.innerHTML = '';
    els.replyPaginationText.textContent = '';
    els.prevReplyPageBtn.disabled = true;
    els.nextReplyPageBtn.disabled = true;
}

function escapeHtml(value) {
    return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}

function debounce(callback, delay = 350) {
    let timer;
    return (...args) => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() => callback(...args), delay);
    };
}

els.loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
        const payload = await api('/api/login', {
            method: 'POST',
            body: JSON.stringify(formData(els.loginForm)),
        });
        saveSession(payload.data);
        els.loginForm.reset();
        showAlert(payload.message);
        showApp();
    } catch (error) {
        showAlert(error.message, 'danger');
    }
});

els.registerForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
        const payload = await api('/api/register', {
            method: 'POST',
            body: JSON.stringify(formData(els.registerForm)),
        });
        saveSession(payload.data);
        els.registerForm.reset();
        showAlert(payload.message);
        showApp();
    } catch (error) {
        showAlert(error.message, 'danger');
    }
});

els.ticketForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
        const payload = await api('/api/tickets', {
            method: 'POST',
            body: JSON.stringify(formData(els.ticketForm)),
        });
        els.ticketForm.reset();
        modals.createTicket.hide();
        showAlert(payload.message);
        await loadTickets(1);
        renderTicketDetail(payload.data.ticket);
        modals.ticket.show();
        await loadTicketReplies(payload.data.ticket.id, 1);
    } catch (error) {
        showAlert(error.message, 'danger');
    }
});

els.replyForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!state.selectedTicketId) {
        return;
    }

    try {
        const payload = await api(`/api/tickets/${state.selectedTicketId}/reply`, {
            method: 'POST',
            body: JSON.stringify(formData(els.replyForm)),
        });
        els.replyForm.reset();
        showAlert(payload.message);
        await loadTicketReplies(state.selectedTicketId, 1);
        await loadTickets();
    } catch (error) {
        showAlert(error.message, 'danger');
    }
});

els.statusForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!state.selectedTicketId) {
        return;
    }

    try {
        const payload = await updateTicketStatus(state.selectedTicketId, els.statusSelect.value);
        showAlert(payload.message);
        renderTicketDetail(payload.data.ticket);
        await loadTicketReplies(state.selectedTicketId, state.repliesPage);
        await loadTickets();
    } catch (error) {
        showAlert(error.message, 'danger');
    }
});

els.logoutBtn.addEventListener('click', async () => {
    try {
        const payload = await api('/api/logout', {
            method: 'POST',
        });
        clearSession();
        resetTicketDetail();
        showAuth();
        showAlert(payload.message);
    } catch (error) {
        clearSession();
        resetTicketDetail();
        showAuth();
        showAlert(error.message, 'warning');
    }
});

els.refreshBtn.addEventListener('click', () => loadTickets());
els.searchInput.addEventListener('input', debounce(() => loadTickets(1)));
els.statusFilter.addEventListener('change', () => loadTickets(1));
els.perPageSelect.addEventListener('change', () => loadTickets(1));
els.prevPageBtn.addEventListener('click', () => loadTickets(Math.max(1, state.page - 1)));
els.nextPageBtn.addEventListener('click', () => loadTickets(state.page + 1));
els.prevReplyPageBtn.addEventListener('click', () => loadTicketReplies(state.selectedTicketId, Math.max(1, state.repliesPage - 1)));
els.nextReplyPageBtn.addEventListener('click', () => loadTicketReplies(state.selectedTicketId, state.repliesPage + 1));
els.ticketModal.addEventListener('hidden.bs.modal', resetTicketDetail);

if (state.token) {
    showApp();
} else {
    showAuth();
}
