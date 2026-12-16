/**
 * SentinelPay — Payment Infrastructure Control Plane
 *
 * Vanilla ES module. No runtime dependencies.
 *
 * Data Provenance:
 *   REAL:  Account balance, transaction data, API health latency, security config states
 *   DERIVED: Transaction totals, status percentages, success/failure counts, volume
 *   DEMO:  TPS chart, P95 latency series, DB pool/replication, idempotency cache hit
 *          — all demo telemetry is clearly marked with [DEMO] badges in the UI
 */

'use strict';

const API_BASE = '/api/v1';

/* ─── State ───────────────────────────────────────────────────────────────── */
import { renderActivity, sampleWorkspace } from './payment-overview';

const state = {
    token: null,
    user: null,
    currentView: 'overview',
    accounts: [],
    demoRecipient: null,
    transfer: null,
    transferInFlight: false,
    selectedAccountId: null,
    transactions: [],
    txCurrentPage: 1,
    txTotalPages: 1,
    txLoadId: 0,
    txLoadedAccountId: null,
    txStatusFilter: '',
    txLoading: false,
    txLoadFailed: false,
    preview: true,
    healthLatency: null,
    healthPollTimer: null,
    telemetryRange: '24h',
};

/* ─── Utilities ───────────────────────────────────────────────────────────── */
const $ = (id) => document.getElementById(id);
const fmt = (n, curr = 'USD') =>
    new Intl.NumberFormat('en-US', { style: 'currency', currency: curr, minimumFractionDigits: 2 }).format(n);
const fmtDate = (iso) => {
    const d = new Date(iso);
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) +
        ' ' + d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
};
const fmtDateShort = (iso) => {
    const d = new Date(iso);
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) +
        ' ' + d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });
};
const truncId = (id) => id ? id.slice(0, 8) + '…' : '—';
const txDisplayId = (id) => id ? 'tx_' + id.replace(/-/g, '').slice(0, 10) : '—';
const idemDisplayId = (key) => key ? 'idem_' + key.replace(/-/g, '').slice(0, 9) + '…' : '—';
const escapeHtml = value => String(value).replace(/[&<>"']/g, character =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]);

/* ─── Toast ───────────────────────────────────────────────────────────────── */
const TOAST_ICONS = {
    success: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>',
    error:   '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#EF4444" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
    info:    '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#3B82F6" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>',
    warning: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#F59E0B" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
};

function toast(message, type = 'info', duration = 3000) {
    const container = $('toast-container');
    const el = document.createElement('div');
    el.className = `toast toast-${type}`;
    el.innerHTML = TOAST_ICONS[type] || '';
    const label = document.createElement('span');
    label.textContent = message;
    el.append(label);
    el.addEventListener('click', () => removeToast(el));
    container.appendChild(el);
    if (duration > 0) setTimeout(() => removeToast(el), duration);
}

function removeToast(el) {
    el.classList.add('removing');
    el.addEventListener('animationend', () => el.remove(), { once: true });
}

/* ─── API Layer ───────────────────────────────────────────────────────────── */
async function apiFetch(path, { method = 'GET', body = null, auth = false, withStatus = false } = {}) {
    const headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    if (auth && state.token) headers['Authorization'] = `Bearer ${state.token}`;

    const start = performance.now();
    const res = await fetch(`${API_BASE}${path}`, {
        method,
        headers,
        body: body ? JSON.stringify(body) : null,
    });
    const latency = Math.round(performance.now() - start);

    if (path === '/health') state.healthLatency = latency;

    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        const err = new Error(data.message || `HTTP ${res.status}`);
        err.code = data.error;
        err.status = res.status;
        throw err;
    }
    return withStatus ? { data: data.data, httpStatus: res.status } : data;
}

/* ─── Health Polling ──────────────────────────────────────────────────────── */
async function pollHealth() {
    try {
        const start = performance.now();
        await apiFetch('/health');
        const ms = Math.round(performance.now() - start);
        state.healthLatency = ms;
        setHealthStatus('online', ms);
    } catch {
        setHealthStatus('offline', null);
    }
}

function setHealthStatus(status, ms) {
    const envDot = $('env-status-dot');
    const envLabel = $('env-status-label');
    const laravelBadge = $('sys-laravel-badge');
    const healthStatus = $('sys-health-status');
    const sysLatencyDetail = $('sys-api-latency-detail');
    const infraApiLatency = $('infra-api-latency');
    const infraApiBadge = $('infra-api-badge');

    if (status === 'online') {
        if (envDot) envDot.className = 'status-dot online';
        if (envLabel) envLabel.textContent = 'API online';
        if (laravelBadge) { laravelBadge.className = 'badge badge-success'; laravelBadge.textContent = 'Healthy'; }
        if (healthStatus) { healthStatus.className = 'badge badge-success'; healthStatus.textContent = '✓ Online'; }
        if (sysLatencyDetail) sysLatencyDetail.textContent = `${ms}ms`;
        if (infraApiLatency) infraApiLatency.textContent = `${ms}ms`;
        if (infraApiBadge) { infraApiBadge.className = 'badge badge-success'; infraApiBadge.textContent = 'Operational'; }

        // Demo telemetry — derived from real latency but presented as demo
        const p95 = Math.round(ms * 1.4 + 8);
        const errRate = (Math.random() * 0.05).toFixed(2);
        const p95El = $('infra-api-p95');
        const errEl = $('infra-api-error');
        if (p95El) p95El.textContent = `${p95}ms`;
        if (errEl) errEl.textContent = `${errRate}%`;
    } else {
        if (envDot) envDot.className = 'status-dot offline';
        if (envLabel) envLabel.textContent = 'API offline';
        if (laravelBadge) { laravelBadge.className = 'badge badge-danger'; laravelBadge.textContent = 'Offline'; }
        if (healthStatus) { healthStatus.className = 'badge badge-danger'; healthStatus.textContent = '✕ Offline'; }
        if (sysLatencyDetail) sysLatencyDetail.textContent = 'Unreachable';
        if (infraApiLatency) infraApiLatency.textContent = '—';
        if (infraApiBadge) { infraApiBadge.className = 'badge badge-danger'; infraApiBadge.textContent = 'Degraded'; }
    }
}

function startHealthPolling() {
    clearInterval(state.healthPollTimer);
    pollHealth();
    state.healthPollTimer = setInterval(pollHealth, 30000);
}

/* ─── Auth ────────────────────────────────────────────────────────────────── */
async function login() {
    const email = $('login-email').value.trim();
    const password = $('login-password').value;
    const btn = $('login-btn');

    if (!email || !password) { showLoginError('Enter email and password.'); return; }

    btn.disabled = true;
    btn.textContent = 'Signing in…';
    hideLoginError();

    try {
        const data = await apiFetch('/auth/login', { method: 'POST', body: { email, password } });
        state.token = data.data.token;
        state.user = data.data.user;
        $('login-password').value = '';
        onAuthenticated();
    } catch (err) {
        showLoginError(err.message || 'Authentication failed.');
        btn.disabled = false;
        btn.textContent = 'Sign in';
    }
}

function showLoginError(msg) {
    const el = $('login-error');
    el.textContent = msg;
    el.style.display = 'block';
}
function hideLoginError() {
    const el = $('login-error');
    if (el) el.style.display = 'none';
}

function openLogin() {
    closeMobileMenu();
    hideLoginError();
    if (!$('login-screen').open) $('login-screen').showModal();
}

function onAuthenticated() {
    $('login-screen').close();
    $('login-btn').disabled = false;
    $('login-btn').textContent = 'Sign in';
    Object.assign(state, {
        preview: false, accounts: [], selectedAccountId: null, transactions: [],
        txCurrentPage: 1, txTotalPages: 1, txLoadedAccountId: null, txLoading: false, txLoadFailed: false,
    });
    updateWorkspaceMode();
    populateAccountSelectors();
    renderPayments();

    const initials = state.user.name.split(' ').map(n => n[0]).join('').slice(0, 2).toUpperCase();
    $('user-avatar').textContent = initials;
    $('user-name-sidebar').textContent = state.user.name;
    $('profile-mode').textContent = 'Signed in';

    loadAccounts();
    navigate('overview');
    generateIdempotencyKey();

    toast(`Authenticated as ${state.user.name}`, 'success');
}

function logout() {
    if (state.token) {
        apiFetch('/auth/logout', { method: 'POST', auth: true }).catch(() => {});
    }
    state.token = null;
    state.user = null;
    state.demoRecipient = null;
    state.transferInFlight = false;
    transferReset();
    showSampleWorkspace();
    $('login-email').value = '';
    $('login-password').value = '';
    $('login-btn').disabled = false;
    $('login-btn').textContent = 'Sign in';
    toast('Signed out.', 'info');
}

function updateWorkspaceMode() {
    $('sample-tag').hidden = !state.preview;
    $('sign-in').hidden = !state.preview;
    $('sign-out').hidden = state.preview;
    $('account-selector').hidden = state.preview;
    $('tx-filter-status').value = '';
    state.txStatusFilter = '';
}

function showSampleWorkspace() {
    const { wallet, transactions } = sampleWorkspace();
    Object.assign(state, {
        preview: true, accounts: [wallet], selectedAccountId: wallet.id, transactions,
        txCurrentPage: 1, txTotalPages: 1, txLoadedAccountId: wallet.id, txLoading: false, txLoadFailed: false,
    });
    $('user-avatar').textContent = 'SP';
    $('user-name-sidebar').textContent = 'Sample workspace';
    $('profile-mode').textContent = 'Read-only preview';
    updateWorkspaceMode();
    navigate('overview');
    renderPayments();
}

function renderPayments() {
    renderLedgerOverview();
    renderLedgerFull();
    updatePagination();
    updatePaymentMetrics();
    updateStatusDistribution();
    updatePaymentActivity();
    updateRiskAlerts();
}

/* ─── Account Loading ─────────────────────────────────────────────────────── */
async function loadAccounts() {
    const token = state.token;
    try {
        const res = await apiFetch('/accounts', { auth: true });
        if (token !== state.token) return;
        state.demoRecipient = res.demo_recipient ?? null;
        if (res.data && Array.isArray(res.data)) {
            state.accounts = res.data.map(a => ({
                id: a.id, balance: a.balance, currency: a.currency, is_active: a.is_active,
            }));
        }
    } catch (err) {
        if (token !== state.token) return;
        console.warn('Account load failed:', err);
        if (state.user?.accounts && Array.isArray(state.user.accounts)) {
            state.accounts = state.user.accounts.map(a => ({
                id: a.id, balance: a.balance, currency: a.currency, is_active: a.is_active,
            }));
        }
    }

    populateAccountSelectors();
    if (state.accounts.length > 0) selectAccount(state.accounts[0].id);
    else renderPayments();
}

function populateAccountSelectors() {
    const sel = $('account-selector');
    const tfSel = $('tf-sender');
    const demoButton = $('tf-demo-recipient');
    const recipient = state.demoRecipient;
    demoButton.hidden = !recipient ||
        !state.accounts.some(account => account.is_active && account.currency === recipient.currency);
    demoButton.textContent = recipient ? `Send to ${recipient.name}` : '';

    if (state.accounts.length === 0) {
        if (sel) sel.innerHTML = '<option value="">No accounts</option>';
        if (tfSel) tfSel.innerHTML = '<option value="">No accounts</option>';
        return;
    }

    const opts = state.accounts.map(a =>
        `<option value="${a.id}">${truncId(a.id)} · ${fmt(a.balance, a.currency)}${!a.is_active ? ' [inactive]' : ''}</option>`
    ).join('');

    for (const select of [sel, tfSel]) {
        if (!select) continue;
        const selected = select.value;
        select.innerHTML = opts;
        if (state.accounts.some(account => account.id === selected)) select.value = selected;
    }
}

function selectAccount(id) {
    if (state.selectedAccountId !== id) {
        state.transactions = [];
        state.txCurrentPage = 1;
        state.txTotalPages = 1;
        state.txLoadedAccountId = null;
    }
    state.selectedAccountId = id;
    loadTransactions();
}

/* ─── Transactions ────────────────────────────────────────────────────────── */
async function loadTransactions(page = 1) {
    if (!state.token || !state.selectedAccountId) return;
    const accountId = state.selectedAccountId;
    const token = state.token;
    const requestId = ++state.txLoadId;
    state.txLoading = true;
    state.txLoadFailed = false;
    if (state.txLoadedAccountId !== accountId) renderPayments();

    try {
        const data = await apiFetch(
            `/accounts/${accountId}/transactions?per_page=20&page=${page}`,
            { auth: true }
        );
        if (requestId !== state.txLoadId || token !== state.token) return;
        state.txCurrentPage = data.data?.current_page ?? page;
        state.txLoadedAccountId = accountId;
        state.transactions = data.data?.data || [];
        state.txTotalPages = data.data?.last_page || 1;

    } catch (err) {
        if (requestId !== state.txLoadId || token !== state.token) return;
        state.txLoadFailed = true;
        toast('Failed to load transactions: ' + err.message, 'error');
    } finally {
        if (requestId === state.txLoadId && token === state.token) {
            state.txLoading = false;
            renderPayments();
        }
    }
}

function updatePaymentMetrics() {
    const txs = state.transactions;
    const completed = txs.filter(t => t.status === 'completed');
    const failed = txs.filter(t => t.status === 'failed');
    const totalCount = txs.length;

    const wallet = state.accounts.find(account => account.id === state.selectedAccountId);
    const currency = wallet?.currency;
    $('kpi-balance').textContent = wallet ? fmt(wallet.balance, currency) : '—';
    $('kpi-balance-sub').textContent = wallet
        ? `${currency} · ${state.preview ? 'Sample wallet' : 'Selected wallet'}`
        : 'Select a wallet';
    const hasData = Boolean(currency && state.txLoadedAccountId === state.selectedAccountId);
    const scope = state.preview ? 'Completed sample payments' : hasData
        ? `Completed payments · page ${state.txCurrentPage}`
        : state.txLoadFailed ? 'Transaction history unavailable' : currency ? 'Loading transactions…' : 'Select a wallet';
    const cents = completed.reduce((sum, { amount }) => {
        const [whole, fraction = ''] = String(amount).split('.');
        return sum + BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'));
    }, 0n);
    const volume = `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
    $('kpi-volume').textContent = hasData ? fmt(volume, currency) : '—';
    $('kpi-volume-sub').textContent = scope;
    $('kpi-ops-count').textContent = hasData ? totalCount : '—';
    $('kpi-ops-sub').textContent = hasData ? `${completed.length} completed · ${failed.length} failed` : scope;
}

function updateStatusDistribution() {
    const body = $('status-dist-body');
    const source = $('status-dist-source');
    if (!body) return;

    const txs = state.transactions;
    if (source) source.textContent = `${txs.length} transactions · page ${state.txCurrentPage}`;
    if (txs.length === 0) {
        body.innerHTML = '<p class="state-empty">No transaction data.</p>';
        return;
    }


    // Count by status
    const statusMap = Object.create(null);
    txs.forEach(tx => {
        statusMap[tx.status] = (statusMap[tx.status] || 0) + 1;
    });

    const total = txs.length;
    const statusConfig = {
        completed:  { label: 'Completed', color: '#10B981' },
        processing: { label: 'Processing', color: '#3B82F6' },
        pending:    { label: 'Pending', color: '#F59E0B' },
        failed:     { label: 'Failed', color: '#EF4444' },
        reversed:   { label: 'Reversed', color: '#8B5CF6' },
    };

    // Sort by count descending
    const sorted = Object.entries(statusMap).sort((a, b) => b[1] - a[1]);

    body.innerHTML = sorted.map(([status, count]) => {
        const cfg = statusConfig[status] || { label: 'Unknown', color: '#64748B' };
        const pct = ((count / total) * 100).toFixed(1);
        return `<div class="status-dist-row">
            <span class="status-dist-label">${cfg.label}</span>
            <div class="status-dist-bar-track">
                <div class="status-dist-bar-fill" style="width:${pct}%;background:${cfg.color};"></div>
            </div>
            <span class="status-dist-count">${count}</span>
            <span class="status-dist-pct">${pct}%</span>
        </div>`;
    }).join('');
}

function updatePaymentActivity() {
    const wallet = state.accounts.find(account => account.id === state.selectedAccountId);
    $('activity-source').textContent = state.preview ? 'Completed sample payments · USD'
        : wallet ? `Completed payments on ledger page ${state.txCurrentPage} · ${wallet.currency}`
            : 'Completed payments for your selected wallet';
    if (!state.transactions.length && (state.txLoading || state.txLoadFailed)) {
        $('activity-chart').innerHTML = `<p class="state-empty">${state.txLoading ? 'Loading payment activity…' : 'Payment activity unavailable.'}</p>`;
        return;
    }
    renderActivity($('activity-chart'), state.transactions, wallet, Number($('activity-range').value), fmt);
}

function updateRiskAlerts() {
    const exceptions = state.transactions.filter(tx => tx.status === 'failed' || tx.status === 'reversed');
    const review = state.preview ? state.transactions.find(tx => tx.status === 'pending') : null;
    const alerts = [];
    if (review) alerts.push(['Review', 'warning', 'Unusual transfer pattern', 'Sample fraud signal · outgoing payment', review]);
    for (const tx of exceptions) {
        alerts.push([
            tx.status === 'failed' ? 'Failed' : 'Reversed', 'danger',
            tx.status === 'failed' ? 'Payment failed' : 'Payment reversed',
            state.preview ? 'Sample payment exception' : `${fmt(tx.amount, tx.currency)} · ${fmtDateShort(tx.created_at)}`, tx,
        ]);
    }

    const source = state.preview ? 'Sample alerts and fraud signals' : 'Payment exceptions · fraud feed unavailable';
    $('risk-source').textContent = source;
    $('security-monitor-source').textContent = source;
    for (const [id, limit] of [['risk-alerts', 2], ['security-monitor-alerts', alerts.length]]) {
        $(id).innerHTML = alerts.length ? alerts.slice(0, limit).map(([status, tone, title, detail, tx]) => `
            <button type="button" class="risk-alert" data-detail="${escapeHtml(tx.id)}">
                <span class="alert-dot badge-${tone}" aria-hidden="true">${tone === 'warning' ? '!' : '×'}</span>
                <span class="alert-copy"><strong>${title}</strong><small>${escapeHtml(detail)}</small></span>
                <span class="badge badge-${tone}">${status}</span>
            </button>`).join('') : `<p class="risk-empty">${state.txLoadFailed ? 'Payment exceptions unavailable.'
                : state.txLoading ? 'Checking payment exceptions…'
                : state.txLoadedAccountId ? 'No failed or reversed payments on this page.' : 'Select a wallet to review payment exceptions.'}</p>`;
    }
}

function renderLedgerOverview() {
    const tbody = $('ledger-overview-body');
    $('recent-source').textContent = state.preview ? 'Latest activity in the sample wallet'
        : state.txCurrentPage > 1 ? `Selected wallet · ledger page ${state.txCurrentPage}` : 'Latest activity for your selected wallet';
    if (!state.transactions.length) {
        const message = state.txLoadFailed ? 'Transaction history unavailable.' : state.txLoading
            ? 'Loading transactions…' : state.selectedAccountId ? 'No transactions yet.' : 'Select a wallet to see its activity.';
        tbody.innerHTML = `<tr><td colspan="4" class="state-empty">${message}</td></tr>`;
        return;
    }

    tbody.innerHTML = state.transactions.slice(0, 5).map(tx => {
        const isSender = tx.sender_id === state.selectedAccountId;
        return `<tr>
            <td><button type="button" class="payment-detail" data-detail="${escapeHtml(tx.id)}">
                <span class="payment-direction ${isSender ? 'is-outgoing' : 'is-incoming'}" aria-hidden="true">${isSender ? '↗' : '↙'}</span>
                <span><strong>${escapeHtml(tx.counterparty ?? (isSender ? 'Outgoing transfer' : 'Incoming transfer'))}</strong>
                <small class="recent-id">${escapeHtml(txDisplayId(tx.id))}</small>
                <small class="recent-mobile-date">${fmtDateShort(tx.created_at)}</small></span>
            </button></td>
            <td class="recent-date">${fmtDateShort(tx.created_at)}</td>
            <td>${statusBadge(tx.status)}</td>
            <td class="recent-amount ${!isSender && tx.status === 'completed' ? 'is-credit' : ''}">${isSender ? '−' : '+'}${fmt(tx.amount, tx.currency)}</td>
        </tr>`;
    }).join('');
}

function renderLedgerFull() {
    const tbody = $('ledger-full-body');
    if (!tbody) return;

    let txs = state.transactions;
    if (state.txStatusFilter) txs = txs.filter(t => t.status === state.txStatusFilter);

    if (txs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="state-empty">No transactions match the filter</td></tr>';
        return;
    }

    tbody.innerHTML = txs.map(tx => `<tr >
        <td>
            <button type="button" class="table-details" data-detail="${escapeHtml(tx.id)}" aria-label="View details for ${escapeHtml(txDisplayId(tx.id))}">
                <code class="text-mono" style="color:var(--color-sp-info);">${txDisplayId(tx.id)}</code>
            </button>
        </td>
        <td class="text-mono text-meta">${truncId(tx.sender_id)}</td>
        <td class="text-mono text-meta">${truncId(tx.receiver_id)}</td>
        <td class="tabular-nums" style="font-weight:600;color:var(--color-sp-text);">${fmt(tx.amount, tx.currency)}</td>
        <td class="text-meta">${tx.currency}</td>
        <td>${statusBadge(tx.status)}</td>
        <td>
            <button data-copy="${escapeHtml(tx.idempotency_key ?? '')}" onclick="event.stopPropagation();window.SP.copyToClipboard(this.dataset.copy)" title="Copy key" style="background:none;border:none;cursor:pointer;" aria-label="Copy idem key">
                <code class="text-mono" style="font-size:0.5625rem;background:var(--color-sp-elevated);padding:1px 4px;border-radius:2px;color:var(--color-sp-text-4);">${escapeHtml(idemDisplayId(tx.idempotency_key))}</code>
            </button>
        </td>
        <td class="text-meta" style="white-space:nowrap;">${fmtDateShort(tx.created_at)}</td>
    </tr>`).join('');
}

function statusBadge(status) {
    const map = {
        completed:  ['badge-success', '✓'],
        processing: ['badge-info', '⟳'],
        pending:    ['badge-warning', '○'],
        failed:     ['badge-danger', '✕'],
        reversed:   ['badge-purple', '↩'],
    };
    const [cls] = Object.hasOwn(map, status) ? map[status] : ['badge-neutral'];
    return `<span class="badge payment-status ${cls}">${escapeHtml(status)}</span>`;
}

function filterTransactions() {
    state.txStatusFilter = $('tx-filter-status').value;
    renderLedgerFull();
}

function updatePagination() {
    $('tx-page-info').textContent = `Page ${state.txCurrentPage} of ${state.txTotalPages}`;
    $('tx-prev-btn').disabled = state.txCurrentPage <= 1;
    $('tx-next-btn').disabled = state.txCurrentPage >= state.txTotalPages;
}

function txPrevPage() { if (state.txCurrentPage > 1) loadTransactions(state.txCurrentPage - 1); }
function txNextPage() { if (state.txCurrentPage < state.txTotalPages) loadTransactions(state.txCurrentPage + 1); }
function refreshLedger() {
    if (state.preview) {
        toast('Showing sample transactions.');
        return;
    }
    loadTransactions(state.txCurrentPage);
}

/* ─── Throughput Chart (DEMO TELEMETRY) ───────────────────────────────────── */
function generateDemoTelemetry(range) {
    // Deterministic seed-based generation — stable across renders
    const seed = range === '1h' ? 42 : range === '24h' ? 137 : 311;
    const points = range === '1h' ? 60 : range === '24h' ? 96 : 168;

    function seededRandom(s) {
        let x = Math.sin(s) * 10000;
        return x - Math.floor(x);
    }

    const tps = [];
    const latency = [];
    for (let i = 0; i < points; i++) {
        const r1 = seededRandom(seed + i * 7);
        const r2 = seededRandom(seed + i * 13 + 99);
        // TPS: oscillating pattern with some variance
        const base = 8 + 6 * Math.sin(i * 0.15) + 4 * Math.sin(i * 0.05);
        tps.push(Math.max(0.5, base + (r1 - 0.5) * 6));
        // Latency: correlated with TPS (higher load = higher latency)
        const latBase = 28 + tps[i] * 1.8;
        latency.push(Math.max(12, latBase + (r2 - 0.5) * 16));
    }

    return { tps, latency, points };
}

function renderThroughputChart() {
    const canvas = $('throughput-chart');
    if (!canvas) return;

    const ctx = canvas.getContext('2d');
    const dpr = window.devicePixelRatio || 1;
    const rect = canvas.getBoundingClientRect();
    canvas.width = rect.width * dpr;
    canvas.height = rect.height * dpr;
    ctx.scale(dpr, dpr);

    const w = rect.width;
    const h = rect.height;
    const padL = 32, padR = 32, padT = 8, padB = 18;
    const chartW = w - padL - padR;
    const chartH = h - padT - padB;

    const data = generateDemoTelemetry(state.telemetryRange);
    const { tps, latency, points } = data;

    const tpsMax = Math.max(...tps) * 1.2;
    const latMax = Math.max(...latency) * 1.2;
    const tpsAvg = tps.reduce((a, b) => a + b, 0) / tps.length;
    const tpsPeak = Math.max(...tps);
    const tpsCurrent = tps[tps.length - 1];
    const p95Current = latency[latency.length - 1];

    // Update labels
    const tpsCurrentEl = $('chart-tps-current');
    const p95CurrentEl = $('chart-p95-current');
    const tpsPeakEl = $('chart-tps-peak');
    const tpsAvgEl = $('chart-tps-avg');
    if (tpsCurrentEl) tpsCurrentEl.textContent = tpsCurrent.toFixed(1);
    if (p95CurrentEl) p95CurrentEl.textContent = `${p95Current.toFixed(0)}ms`;
    if (tpsPeakEl) tpsPeakEl.textContent = tpsPeak.toFixed(1);
    if (tpsAvgEl) tpsAvgEl.textContent = tpsAvg.toFixed(1);

    // Clear
    ctx.clearRect(0, 0, w, h);

    // Grid
    ctx.strokeStyle = '#1C2537';
    ctx.lineWidth = 0.5;
    for (let i = 0; i <= 4; i++) {
        const y = padT + (chartH / 4) * i;
        ctx.beginPath();
        ctx.moveTo(padL, y);
        ctx.lineTo(w - padR, y);
        ctx.stroke();
    }

    // Y-axis labels (TPS left, Latency right)
    ctx.font = '9px "JetBrains Mono", monospace';
    ctx.fillStyle = '#475569';
    ctx.textAlign = 'right';
    for (let i = 0; i <= 4; i++) {
        const y = padT + (chartH / 4) * i;
        const val = tpsMax * (1 - i / 4);
        ctx.fillText(val.toFixed(0), padL - 4, y + 3);
    }
    ctx.textAlign = 'left';
    for (let i = 0; i <= 4; i++) {
        const y = padT + (chartH / 4) * i;
        const val = latMax * (1 - i / 4);
        ctx.fillText(`${val.toFixed(0)}ms`, w - padR + 4, y + 3);
    }

    // TPS area fill
    ctx.beginPath();
    ctx.moveTo(padL, padT + chartH);
    for (let i = 0; i < points; i++) {
        const x = padL + (chartW / (points - 1)) * i;
        const y = padT + chartH - (tps[i] / tpsMax) * chartH;
        ctx.lineTo(x, y);
    }
    ctx.lineTo(padL + chartW, padT + chartH);
    ctx.closePath();
    const gradient = ctx.createLinearGradient(0, padT, 0, padT + chartH);
    gradient.addColorStop(0, '#3B82F618');
    gradient.addColorStop(1, '#3B82F603');
    ctx.fillStyle = gradient;
    ctx.fill();

    // TPS line
    ctx.beginPath();
    ctx.strokeStyle = '#3B82F6';
    ctx.lineWidth = 1.5;
    ctx.lineJoin = 'round';
    for (let i = 0; i < points; i++) {
        const x = padL + (chartW / (points - 1)) * i;
        const y = padT + chartH - (tps[i] / tpsMax) * chartH;
        i === 0 ? ctx.moveTo(x, y) : ctx.lineTo(x, y);
    }
    ctx.stroke();

    // Latency line
    ctx.beginPath();
    ctx.strokeStyle = '#F59E0B';
    ctx.lineWidth = 1;
    ctx.setLineDash([3, 3]);
    for (let i = 0; i < points; i++) {
        const x = padL + (chartW / (points - 1)) * i;
        const y = padT + chartH - (latency[i] / latMax) * chartH;
        i === 0 ? ctx.moveTo(x, y) : ctx.lineTo(x, y);
    }
    ctx.stroke();
    ctx.setLineDash([]);
}

function setTelemetryRange(range) {
    state.telemetryRange = range;
    // Update active button
    document.querySelectorAll('.telemetry-range-btn').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.range === range);
    });
    renderThroughputChart();
}

/* ─── Transaction Detail Drawer ───────────────────────────────────────────── */
function openTxDetail(txId) {
    const tx = state.transactions.find(t => t.id === txId);
    if (!tx) return;

    const isSender = tx.sender_id == state.selectedAccountId;
    const content = $('detail-drawer-content');

    content.innerHTML = `
        <!-- Header -->
        <div class="detail-section">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
                <span style="font-size:1.125rem;font-weight:700;color:${isSender ? 'var(--color-sp-danger)' : 'var(--color-sp-success)'};">
                    ${isSender ? '-' : '+'}${fmt(tx.amount, tx.currency)}
                </span>
                ${statusBadge(tx.status)}
            </div>
            <div class="detail-row">
                <span class="detail-label">Transaction ID</span>
                <button onclick="window.SP.copyToClipboard('${tx.id}')" style="background:none;border:none;cursor:pointer;padding:0;" title="Copy">
                    <code class="text-mono" style="color:var(--color-sp-info);font-size:0.625rem;">${tx.id}</code>
                </button>
            </div>
            <div class="detail-row">
                <span class="detail-label">Created</span>
                <span class="detail-value">${fmtDate(tx.created_at)}</span>
            </div>
            <div class="detail-row">
                <span class="detail-label">Currency</span>
                <span class="detail-value">${tx.currency}</span>
            </div>
        </div>

        <!-- Accounts -->
        <div class="detail-section">
            <div class="text-section" style="margin-bottom:6px;">Accounts</div>
            <div class="detail-row">
                <span class="detail-label">Sender</span>
                <button onclick="window.SP.copyToClipboard('${tx.sender_id}')" style="background:none;border:none;cursor:pointer;padding:0;" title="Copy">
                    <code class="text-mono" style="font-size:0.625rem;color:var(--color-sp-text-2);">${tx.sender_id}</code>
                </button>
            </div>
            <div class="detail-row">
                <span class="detail-label">Receiver</span>
                <button onclick="window.SP.copyToClipboard('${tx.receiver_id}')" style="background:none;border:none;cursor:pointer;padding:0;" title="Copy">
                    <code class="text-mono" style="font-size:0.625rem;color:var(--color-sp-text-2);">${tx.receiver_id}</code>
                </button>
            </div>
        </div>

        <!-- Security -->
        <div class="detail-section">
            <div class="text-section" style="margin-bottom:6px;">Security & Integrity</div>
            <div class="detail-row">
                <span class="detail-label">Idempotency Key</span>
                <button data-copy="${escapeHtml(tx.idempotency_key ?? '')}" onclick="window.SP.copyToClipboard(this.dataset.copy)" style="background:none;border:none;cursor:pointer;padding:0;" title="Copy">
                    <code class="text-mono" style="font-size:0.625rem;color:var(--color-sp-text-2);overflow-wrap:anywhere;">${escapeHtml(tx.idempotency_key || '—')}</code>
                </button>
            </div>
            ${tx.payload_hash ? `<div class="detail-row">
                <span class="detail-label">Payload Hash</span>
                <code class="text-mono text-meta" style="font-size:0.5625rem;">${tx.payload_hash.slice(0, 16)}…</code>
            </div>` : ''}
            <div class="detail-row">
                <span class="detail-label">HMAC Signature</span>
                ${tx.signature ? `<span class="badge badge-success">✓ Signed</span>` :
                    `<span class="text-meta" style="font-size:0.625rem;">Bearer auth (no HMAC)</span>`}
            </div>
        </div>

        ${tx.updated_at ? `<div class="detail-section detail-row">
            <span class="detail-label">Record updated</span>
            <span class="detail-value">${fmtDate(tx.updated_at)}</span>
        </div>` : ''}

        ${tx.failure_reason ? `
        <div class="detail-section">
            <div class="text-section" style="margin-bottom:6px;">Failure</div>
            <div style="padding:6px 8px;background:var(--color-sp-danger-soft);border:1px solid #EF444420;border-radius:4px;font-size:0.75rem;color:var(--color-sp-danger);">
                ${escapeHtml(tx.failure_reason)}
            </div>
        </div>` : ''}
    `;

    if (!$('detail-drawer').open) $('detail-drawer').showModal();
}

function closeDrawer() {
    $('detail-drawer').close();
}

/* ─── Navigation ──────────────────────────────────────────────────────────── */
function navigate(viewId) {
    if (viewId === 'transfer' && state.preview) {
        openLogin();
        return;
    }
    const views = {
        overview: 'Overview', transactions: 'Transactions', transfer: 'Transfers',
        security: 'Security center', system: 'System health',
    };
    if (!Object.hasOwn(views, viewId)) return;
    Object.keys(views).forEach(v => {
        const el = $(`view-${v}`);
        if (el) el.style.display = v === viewId ? '' : 'none';
        const navBtn = $(`nav-${v}`);
        if (navBtn) {
            navBtn.classList.toggle('active', v === viewId);
            if (v === viewId) navBtn.setAttribute('aria-current', 'page');
            else navBtn.removeAttribute('aria-current');
        }
    });
    state.currentView = viewId;

    $('current-location').textContent = views[viewId];
    $('content-area').scrollTop = 0;
    if (viewId === 'system') renderThroughputChart();
    if (viewId === 'transactions') renderLedgerFull();
    if (viewId === 'overview' && !state.preview && state.txCurrentPage > 1) loadTransactions(1);
    if (viewId === 'transfer') { populateAccountSelectors(); generateIdempotencyKey(); }

    closeMobileMenu();
}

/* ─── Transfer Flow ───────────────────────────────────────────────────────── */
function generateIdempotencyKey() {
    const el = $('tf-idem-key');
    if (el) el.value = crypto.randomUUID();
}

function regenIdempotencyKey() {
    generateIdempotencyKey();
    toast('Idempotency key regenerated', 'info', 1500);
}

function useDemoRecipient() {
    const recipient = state.demoRecipient;
    const sender = state.accounts.find(account => account.is_active && account.currency === recipient?.currency);
    if (!sender) return;

    $('tf-sender').value = sender.id;
    $('tf-receiver').value = recipient.id;
    $('tf-currency').value = recipient.currency;
    if (!$('tf-amount').value) $('tf-amount').value = '10.00';
    $('tf-amount').focus();
}

function transferReview() {
    $('transfer-draft-error').style.display = 'none';
    const payload = {
        sender_account_id: $('tf-sender').value,
        receiver_account_id: $('tf-receiver').value.trim().toLowerCase(),
        amount: $('tf-amount').value.trim(),
        currency: $('tf-currency').value,
        idempotency_key: $('tf-idem-key').value,
    };

    const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    if (!uuid.test(payload.sender_account_id)) return showDraftError('Select a valid sender account.');
    if (!uuid.test(payload.receiver_account_id)) return showDraftError('Receiver must be a valid UUID.');
    if (payload.sender_account_id.toLowerCase() === payload.receiver_account_id) {
        return showDraftError('Sender and receiver must differ.');
    }
    if (!/^\d+(\.\d{1,2})?$/.test(payload.amount) || Number(payload.amount) < 0.01 || Number(payload.amount) > 999999999.99) {
        return showDraftError('Enter an amount from 0.01 to 999,999,999.99 with up to two decimal places.');
    }
    if (!payload.idempotency_key) return showDraftError('Idempotency key missing.');

    const demo = state.demoRecipient?.id === payload.receiver_account_id &&
        state.demoRecipient.currency === payload.currency;
    state.transfer = { payload, demo, attempts: {}, receipt: null, balanceBefore: null };
    renderTransferDetails($('transfer-review-details'), [
        ['Sender', payload.sender_account_id],
        ['Receiver', demo ? `${state.demoRecipient.name} (${payload.receiver_account_id})` : payload.receiver_account_id],
        ['Amount', fmt(payload.amount, payload.currency)],
        ['Idempotency key', payload.idempotency_key],
    ]);
    showStep(2);
    $('transfer-confirm-btn').focus();
}

function transferBack() {
    state.transfer = null;
    showStep(1);
    $('tf-sender').focus();
}

function transferSubmit() {
    if (state.transfer && !state.transfer.attempts.original) sendTransfer('original');
}

function transferRetry() {
    if (state.transfer?.attempts.original) sendTransfer('retry');
}

function transferConflict() {
    const transfer = state.transfer;
    if (transfer?.demo && replayMatchesReceipt(transfer)) sendTransfer('conflict');
}

function replayMatchesReceipt(transfer) {
    return transfer.attempts.retry?.replayed === true;
}

async function sendTransfer(kind) {
    if (!state.token || !state.transfer || state.transferInFlight) return;
    const token = state.token;
    const transfer = state.transfer;
    const originalPayload = transfer.payload;
    // The conflict probe varies only the amount and runs after a confirmed replay.
    const payload = kind === 'conflict'
        ? { ...originalPayload, amount: Number(originalPayload.amount) === 1 ? '2.00' : '1.00' }
        : originalPayload;

    state.transferInFlight = true;
    showStep(3);
    const status = $('transfer-processing-label');
    status.textContent = kind === 'original' ? 'Reading sender balance…' : 'Waiting for the transfer API…';

    try {
        if (kind === 'original') transfer.balanceBefore = await readSenderBalance(payload.sender_account_id);
        if (token !== state.token) return;
        status.textContent = 'Waiting for the transfer API…';

        let attempt;
        try {
            const { data, httpStatus } = await apiFetch('/transfers', {
                method: 'POST', body: payload, auth: true, withStatus: true,
            });
            const receipt = data?.transaction_id && data.idempotency_key === payload.idempotency_key ? data : null;
            attempt = { httpStatus, receipt, message: receipt ? '' : 'The response did not contain a matching transfer receipt.' };
        } catch (error) {
            attempt = {
                httpStatus: error.status,
                errorCode: error.code,
                message: error.status ? error.message : 'No response received. Retry the same request to check the outcome.',
            };
        }

        if (token !== state.token) return;
        status.textContent = 'Response received. Refreshing sender balance…';
        attempt.balance = await readSenderBalance(payload.sender_account_id);
        attempt.amount = payload.amount;
        if (token !== state.token) return;

        if (kind !== 'conflict' && attempt.receipt) {
            attempt.replayed = transfer.receipt?.transaction_id === attempt.receipt.transaction_id;
            transfer.receipt ??= attempt.receipt;
        }
        transfer.attempts[kind] = attempt;
        const sender = state.accounts.find(account => account.id === payload.sender_account_id);
        if (sender && attempt.balance !== null) {
            sender.balance = attempt.balance;
            populateAccountSelectors();
            updatePaymentMetrics();
        }
        showTransferResult(transfer, kind);
        if (attempt.receipt && state.selectedAccountId === payload.sender_account_id) loadTransactions(1);
    } finally {
        if (token === state.token) state.transferInFlight = false;
    }
}

async function readSenderBalance(senderId) {
    try {
        const { data } = await apiFetch(`/accounts/${senderId}/balance`, { auth: true });
        return data?.balance ?? null;
    } catch {
        return null;
    }
}

function renderTransferDetails(container, rows) {
    container.replaceChildren();
    for (const [label, value] of rows) {
        const row = document.createElement('div');
        const name = document.createElement('dt');
        const detail = document.createElement('dd');
        name.textContent = label;
        detail.textContent = value;
        detail.className = 'text-mono';
        row.append(name, detail);
        container.append(row);
    }
}

function showTransferResult(transfer, kind) {
    const { attempts, payload, balanceBefore, receipt } = transfer;
    const formatBalance = balance => balance === null ? 'Unavailable' : fmt(balance, payload.currency);
    const details = $('transfer-receipt-details');
    details.hidden = !receipt;
    if (receipt) {
        renderTransferDetails(details, [
            ['Transaction ID', receipt.transaction_id],
            ['Status', receipt.status],
            ['Amount', fmt(receipt.amount, receipt.currency)],
            ['Idempotency key', receipt.idempotency_key],
            ['Sender balance before', formatBalance(balanceBefore)],
        ]);
    }

    const latest = attempts[kind];
    const confirmedConflict = latest.httpStatus === 409 && latest.errorCode === 'IDEMPOTENCY_CONFLICT';
    let message = latest.message;
    if (kind === 'retry' && replayMatchesReceipt(transfer)) {
        message = 'The API returned the original transaction ID.';
    }
    if (kind === 'conflict' && confirmedConflict) {
        message = 'The API rejected the changed amount for this idempotency key.';
    }
    if (kind === 'conflict' && latest.receipt) {
        message = 'Unexpected response: the API accepted the changed amount.';
    }
    $('transfer-result-message').textContent = message;
    $('transfer-result-title').textContent = receipt ? 'Transfer Receipt' : 'Transfer Response';

    const responses = $('transfer-attempts');
    responses.replaceChildren();
    const labels = { original: 'Original request', retry: 'Same request', conflict: 'Changed amount' };
    for (const [name, attempt] of Object.entries(attempts)) {
        const item = document.createElement('li');
        const heading = document.createElement('strong');
        heading.textContent = labels[name];
        const response = document.createElement('span');
        response.className = 'text-meta';
        const http = attempt.httpStatus ? `HTTP ${attempt.httpStatus}` : 'No response';
        response.textContent = `${http} · ${fmt(attempt.amount, payload.currency)} · Sender balance ${formatBalance(attempt.balance)}`;
        const outcome = document.createElement('span');
        outcome.className = 'text-mono transfer-attempt-outcome';
        outcome.textContent = attempt.receipt?.transaction_id ?? attempt.errorCode ?? attempt.message;
        item.append(heading, response, outcome);
        responses.append(item);
    }

    $('transfer-conflict').hidden = !transfer.demo || !replayMatchesReceipt(transfer);
    showStep(4);
    if (state.currentView === 'transfer') $('transfer-result-title').focus();
}


function showDraftError(msg) {
    const el = $('transfer-draft-error');
    el.textContent = msg; el.style.display = 'block';
}

function showStep(n) {
    [1,2,3,4].forEach(i => {
        const el = $(`transfer-step-${i}`);
        if (el) el.style.display = i === n ? '' : 'none';
    });
    [1,2,3,4].forEach(i => {
        const dot = $(`step-dot-${i}`);
        if (dot) dot.className = `step-dot ${i < n ? 'done' : i === n ? 'active' : 'pending'}`;
    });
}

function transferReset() {
    if (state.transferInFlight) return;
    state.transfer = null;
    showStep(1);
    generateIdempotencyKey();
    $('transfer-draft-error').style.display = 'none';
    $('tf-receiver').value = '';
    $('tf-amount').value = '';
    if (state.token && state.currentView === 'transfer') $('tf-sender').focus();
}

/* ─── Command Palette ─────────────────────────────────────────────────────── */
const PALETTE_ITEMS = [
    { label: 'Overview',   icon: '⊞', action: () => navigate('overview') },
    { label: 'Transactions',    icon: '↯', action: () => navigate('transactions') },
    { label: 'New Transfer',    icon: '↓', action: () => navigate('transfer') },
    { label: 'Security center', icon: '🔒', action: () => navigate('security') },
    { label: 'System health', icon: '⬡', action: () => navigate('system') },
    { label: 'Refresh',         icon: '↺', action: () => refreshLedger() },
    { label: 'Sign in', icon: '→', action: openLogin, preview: true },
    { label: 'Sign out', icon: '→', action: logout, preview: false },
];

function openCommandPalette() {
    $('palette-input').value = '';
    renderPaletteItems('');
    if (!$('command-palette').open) $('command-palette').showModal();
    $('palette-input').focus();
}

function closeCommandPalette() {
    $('command-palette').close();
}

function renderPaletteItems(query) {
    const q = query.trim().toLowerCase();
    const results = $('palette-results');
    const items = PALETTE_ITEMS.filter(item =>
        (item.preview === undefined || item.preview === state.preview) && item.label.toLowerCase().includes(q));
    if (q.length >= 3) {
        for (const tx of state.transactions.filter(tx => tx.id.toLowerCase().includes(q)
            || txDisplayId(tx.id).toLowerCase().includes(q)).slice(0, 6)) {
            items.push({ label: txDisplayId(tx.id), icon: '↗', action: () => openTxDetail(tx.id) });
        }
    }
    results.replaceChildren();
    for (const item of items) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn-ghost palette-result';
        button.textContent = `${item.icon}  ${item.label}`;
        button.addEventListener('click', () => {
            closeCommandPalette();
            item.action();
        });
        results.append(button);
    }
    if (!items.length) results.innerHTML = '<p class="state-empty">No results.</p>';
}

/* ─── Mobile ──────────────────────────────────────────────────────────────── */
function openMobileMenu() {
    $('mobile-menu-btn').setAttribute('aria-expanded', 'true');
    $('sidebar').classList.add('mobile-open');
    $('sidebar').querySelector('.brand-link').focus();
    $('mobile-backdrop').classList.add('open');
}
function closeMobileMenu() {
    const sidebar = $('sidebar');
    const menu = $('mobile-menu-btn');
    if (sidebar.classList.contains('mobile-open') && sidebar.contains(document.activeElement)) menu.focus();
    menu.setAttribute('aria-expanded', 'false');
    sidebar.classList.remove('mobile-open');
    $('mobile-backdrop').classList.remove('open');
}

/* ─── Clipboard ───────────────────────────────────────────────────────────── */
function copyToClipboard(text) {
    navigator.clipboard.writeText(text).then(() => {
        toast(`Copied: ${String(text).slice(0, 20)}${String(text).length > 20 ? '…' : ''}`, 'info', 1500);
    }).catch(() => toast('Copy failed', 'error', 1500));
}

/* ─── Account Selector ────────────────────────────────────────────────────── */
function onAccountChange(e) {
    const id = e.target.value;
    if (id) selectAccount(id);
}

/* ─── Keyboard ────────────────────────────────────────────────────────────── */
function setupKeyboard() {
    document.addEventListener('keydown', (e) => {
        if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
            e.preventDefault();
            if ($('login-screen').open || $('detail-drawer').open) return;
            $('command-palette').open ? closeCommandPalette() : openCommandPalette();
        }
        if (e.key === 'Escape') {
            closeMobileMenu();
        }
    });
}

/* ─── Sidebar Toggle ──────────────────────────────────────────────────────── */
function setupSidebar() {
    const btn = $('sidebar-toggle');
    btn.addEventListener('click', () => {
        const collapsed = $('sidebar').classList.toggle('collapsed');
        btn.setAttribute('aria-expanded', String(!collapsed));
        btn.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
    });
}

/* ─── Login Form ──────────────────────────────────────────────────────────── */
function setupLoginForm() {
    const form = $('login-form');
    if (form) form.addEventListener('submit', (e) => { e.preventDefault(); login(); });
}

/* ─── Window Resize (redraw chart) ────────────────────────────────────────── */
function setupResize() {
    let resizeTimeout;
    window.addEventListener('resize', () => {
        clearTimeout(resizeTimeout);
        resizeTimeout = setTimeout(() => {
            if (state.currentView === 'system') renderThroughputChart();
        }, 150);
    });
}

/* ─── Public API ──────────────────────────────────────────────────────────── */
window.SP = {
    navigate,
    openLogin,
    logout,
    refreshLedger,
    filterTransactions,
    txPrevPage,
    txNextPage,
    openCommandPalette,
    closeCommandPalette,
    paletteSearch: renderPaletteItems,
    openMobileMenu,
    closeMobileMenu,
    transferReview,
    transferBack,
    transferSubmit,
    transferRetry,
    transferConflict,
    transferReset,
    useDemoRecipient,
    regenIdempotencyKey,
    generateIdempotencyKey,
    copyToClipboard,
    openTxDetail,
    closeDrawer,
    setTelemetryRange,

};

/* ─── Boot ────────────────────────────────────────────────────────────────── */
document.addEventListener('DOMContentLoaded', () => {
    setupLoginForm();
    setupKeyboard();
    setupSidebar();
    setupResize();

    const accountSel = $('account-selector');
    if (accountSel) accountSel.addEventListener('change', onAccountChange);

    $('activity-range').addEventListener('change', updatePaymentActivity);
    $('content-area').addEventListener('click', event => {
        const trigger = event.target.closest('button[data-detail]');
        if (trigger) openTxDetail(trigger.dataset.detail);
    });
    for (const id of ['login-screen', 'command-palette', 'detail-drawer']) {
        const dialog = $(id);
        dialog.addEventListener('click', event => {
            if (event.target !== dialog) return;
            const bounds = dialog.getBoundingClientRect();
            if (event.clientX < bounds.left || event.clientX > bounds.right ||
                event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
        });
    }
    showSampleWorkspace();
    startHealthPolling();
});
