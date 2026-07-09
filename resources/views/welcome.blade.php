<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticket System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.6/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{{ asset('css/ticket-system.css') }}?v=2026051703" rel="stylesheet">
</head>
<body>
    <nav class="navbar navbar-expand-lg bg-white border-bottom sticky-top">
        <div class="container-fluid px-3 px-lg-4">
            <a class="navbar-brand fw-semibold" href="/">Ticket System</a>
            <div class="d-flex align-items-center gap-3">
                <span id="currentUserLabel" class="text-secondary small d-none"></span>
                <button id="logoutBtn" class="btn btn-outline-secondary btn-sm d-none" type="button">Logout</button>
            </div>
        </div>
    </nav>

    <main class="container-fluid px-3 px-lg-4 py-4">
        <div id="alertBox" class="alert d-none" role="alert"></div>

        <section id="authView" class="auth-shell">
            <div class="auth-panel bg-white border">
                <ul class="nav nav-tabs" id="authTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="loginTab" data-bs-toggle="tab" data-bs-target="#loginPane" type="button" role="tab">Login</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="registerTab" data-bs-toggle="tab" data-bs-target="#registerPane" type="button" role="tab">Register</button>
                    </li>
                </ul>

                <div class="tab-content p-4">
                    <div class="tab-pane fade show active" id="loginPane" role="tabpanel" tabindex="0">
                        <form id="loginForm" class="vstack gap-3">
                            <div>
                                <label class="form-label" for="loginEmail">Email</label>
                                <input id="loginEmail" name="email" class="form-control" type="email" autocomplete="email" required>
                            </div>
                            <div>
                                <label class="form-label" for="loginPassword">Password</label>
                                <input id="loginPassword" name="password" class="form-control" type="password" autocomplete="current-password" required>
                            </div>
                            <button class="btn btn-primary w-100" type="submit">Login</button>
                        </form>
                    </div>

                    <div class="tab-pane fade" id="registerPane" role="tabpanel" tabindex="0">
                        <form id="registerForm" class="vstack gap-3">
                            <div>
                                <label class="form-label" for="registerName">Name</label>
                                <input id="registerName" name="name" class="form-control" type="text" autocomplete="name" required>
                            </div>
                            <div>
                                <label class="form-label" for="registerEmail">Email</label>
                                <input id="registerEmail" name="email" class="form-control" type="email" autocomplete="email" required>
                            </div>
                            <div>
                                <label class="form-label" for="registerPassword">Password</label>
                                <input id="registerPassword" name="password" class="form-control" type="password" autocomplete="new-password" minlength="8" required>
                            </div>
                            <button class="btn btn-primary w-100" type="submit">Create Account</button>
                        </form>
                    </div>
                </div>
            </div>
        </section>

        <section id="appView" class="d-none">
            <div class="panel bg-white border mb-4">
                <div class="p-3 border-bottom d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3">
                    <div>
                        <h1 class="h4 mb-1">Tickets</h1>
                        <div class="text-secondary small">Search, filter, create, and manage tickets.</div>
                    </div>
                    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#createTicketModal">Create Ticket</button>
                </div>
                <div class="p-3">
                    <div class="row g-3 align-items-end">
                        <div class="col-12 col-lg">
                            <label class="form-label" for="searchInput">Search Title</label>
                            <input id="searchInput" class="form-control" type="search" placeholder="Search by ticket title">
                        </div>
                        <div class="col-6 col-lg-3">
                            <label class="form-label" for="statusFilter">Status</label>
                            <select id="statusFilter" class="form-select">
                                <option value="">All</option>
                                <option value="open">Open</option>
                                <option value="pending">Pending</option>
                                <option value="closed">Closed</option>
                            </select>
                        </div>
                        <div class="col-6 col-lg-2">
                            <label class="form-label" for="perPageSelect">Per Page</label>
                            <select id="perPageSelect" class="form-select">
                                <option value="10">10</option>
                                <option value="15" selected>15</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                            </select>
                        </div>
                        <div class="col-12 col-lg-auto">
                            <button id="refreshBtn" class="btn btn-outline-secondary w-100" type="button">Refresh</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel bg-white border">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Ticket</th>
                                <th class="text-nowrap">Status</th>
                                <th class="text-nowrap">Replies</th>
                                <th class="text-nowrap">Created</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody id="ticketTableBody"></tbody>
                    </table>
                </div>

                <div id="ticketEmpty" class="empty-state border-top p-4 text-center text-secondary d-none">
                    No tickets found.
                </div>

                <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 p-3 border-top">
                    <div id="paginationText" class="text-secondary small"></div>
                    <div class="btn-group" role="group" aria-label="Pagination">
                        <button id="prevPageBtn" class="btn btn-outline-secondary" type="button">Previous</button>
                        <button id="nextPageBtn" class="btn btn-outline-secondary" type="button">Next</button>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <div class="modal fade" id="createTicketModal" tabindex="-1" aria-labelledby="createTicketModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="createTicketModalLabel">Create Ticket</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="ticketForm">
                    <div class="modal-body vstack gap-3">
                        <div>
                            <label class="form-label" for="ticketTitle">Title</label>
                            <input id="ticketTitle" name="title" class="form-control" type="text" maxlength="255" required>
                        </div>
                        <div>
                            <label class="form-label" for="ticketDescription">Description</label>
                            <textarea id="ticketDescription" name="description" class="form-control" rows="5" required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancel</button>
                        <button class="btn btn-primary" type="submit">Create Ticket</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="ticketModal" tabindex="-1" aria-labelledby="detailTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header align-items-start">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <h2 id="detailTitle" class="modal-title h5">Ticket</h2>
                            <span id="selectedStatus" class="badge text-bg-secondary d-none"></span>
                        </div>
                        <p id="detailDescription" class="text-secondary small mb-0"></p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form id="statusForm" class="row g-2 align-items-end mb-4">
                        <div class="col-12 col-sm">
                            <label class="form-label" for="statusSelect">Status</label>
                            <select id="statusSelect" name="status" class="form-select">
                                <option value="open">Open</option>
                                <option value="pending">Pending</option>
                                <option value="closed">Closed</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-auto">
                            <button class="btn btn-outline-primary w-100" type="submit">Update</button>
                        </div>
                    </form>

                    <div class="border-top pt-4">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <h3 class="h6 mb-0">Replies</h3>
                            <span id="replyCount" class="text-secondary small"></span>
                        </div>
                        <div id="replyList" class="reply-list vstack gap-2 mb-3"></div>
                        <div class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2 mb-3">
                            <div id="replyPaginationText" class="text-secondary small"></div>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Reply pagination">
                                <button id="prevReplyPageBtn" class="btn btn-outline-secondary" type="button">Previous</button>
                                <button id="nextReplyPageBtn" class="btn btn-outline-secondary" type="button">Next</button>
                            </div>
                        </div>
                        <form id="replyForm" class="vstack gap-2">
                            <label class="form-label" for="replyMessage">Add Reply</label>
                            <textarea id="replyMessage" name="message" class="form-control" rows="3" maxlength="5000" required></textarea>
                            <button class="btn btn-primary align-self-start" type="submit">Send Reply</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.6/dist/js/bootstrap.bundle.min.js"></script>
    <script src="{{ asset('js/ticket-system.js') }}"></script>
</body>
</html>
