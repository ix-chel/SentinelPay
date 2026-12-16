<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SentinelPay — Payment Workspace</title>
    <meta name="description" content="Monitor wallet balances, payments, and security from the SentinelPay workspace.">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">

    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        <link rel="stylesheet" href="/css/app.css">
    @endif
</head>
<body>

<!-- ═══════════════════════════════════════════════════════════════════════
     LOGIN
     ═══════════════════════════════════════════════════════════════════════ -->
<dialog id="login-screen" aria-labelledby="login-title">
    <div class="login-heading">
        <span class="brand-mark"><x-payment-icon name="brand" :size="22" /></span>
        <button type="button" class="btn-ghost icon-button" onclick="this.closest('dialog').close()" aria-label="Close sign-in">
            <x-payment-icon name="close" :size="18" />
        </button>
    </div>
    <h1 id="login-title">Sign in to SentinelPay</h1>
    <p>Connect to your account to manage payments.</p>
    <div id="login-error" role="alert" style="display:none;"></div>
    <form id="login-form">
        <label for="login-email">Email
            <input id="login-email" type="email" class="sp-input" placeholder="you@example.com" autocomplete="username" required>
        </label>
        <label for="login-password">Password
            <input id="login-password" type="password" class="sp-input" autocomplete="current-password" required>
        </label>
        <button id="login-btn" type="submit" class="btn-primary">Sign in</button>
    </form>
</dialog>

<div id="app-shell">
    <div id="mobile-backdrop" onclick="window.SP.closeMobileMenu()"></div>
    <aside id="sidebar" aria-label="Workspace sidebar">
        <div class="sidebar-brand">
            <button type="button" class="brand-link" onclick="window.SP.navigate('overview')" aria-label="SentinelPay overview">
                <span class="brand-mark"><x-payment-icon name="brand" :size="23" /></span>
                <span class="logo-text">SentinelPay</span>
            </button>
            <button id="sidebar-toggle" class="btn-ghost icon-button" type="button" aria-label="Collapse sidebar" aria-expanded="true">
                <x-payment-icon name="panel" :size="17" />
            </button>
        </div>
        <nav class="workspace-nav" aria-label="Main navigation">
            <div class="sidebar-group-label">Workspace</div>
            @foreach (['overview' => 'Overview', 'transactions' => 'Transactions', 'transfer' => 'Transfers'] as $view => $label)
                <button type="button" class="nav-item" id="nav-{{ $view }}" onclick="window.SP.navigate('{{ $view }}')" aria-label="{{ $label }}" title="{{ $label }}">
                    <x-payment-icon :name="$view === 'transfer' ? 'send' : $view" :size="18" />
                    <span class="nav-label">{{ $label }}</span>
                </button>
            @endforeach
            <div class="sidebar-group-label">Management</div>
            @foreach (['security' => ['Security center', 'shield'], 'system' => ['System health', 'system']] as $view => [$label, $icon])
                <button type="button" class="nav-item" id="nav-{{ $view }}" onclick="window.SP.navigate('{{ $view }}')" aria-label="{{ $label }}" title="{{ $label }}">
                    <x-payment-icon :name="$icon" :size="18" />
                    <span class="nav-label">{{ $label }}</span>
                </button>
            @endforeach
        </nav>
        <div class="sidebar-bottom">
            <div class="workspace-status">
                <span class="status-dot pending" id="env-status-dot"></span>
                <span id="env-status-label" class="nav-label">Checking API</span>
            </div>
            <div class="sidebar-profile">
                <span id="user-avatar" class="profile-avatar">SP</span>
                <div class="nav-label profile-text">
                    <strong id="user-name-sidebar">Sample workspace</strong>
                    <span id="profile-mode">Read-only preview</span>
                </div>
                <button id="sign-out" type="button" onclick="window.SP.logout()" class="btn-ghost icon-button" title="Sign out" aria-label="Sign out" hidden>
                    <x-payment-icon name="logout" :size="17" />
                </button>
            </div>
        </div>
    </aside>

    <!-- ─── MAIN ────────────────────────────────────────────────────────── -->
    <div style="flex:1;display:flex;flex-direction:column;min-width:0;overflow:hidden;">

        <header class="sp-topbar">
            <div class="topbar-location">
                <button id="mobile-menu-btn" class="btn-ghost icon-button" type="button" onclick="window.SP.openMobileMenu()" aria-label="Open menu" aria-controls="sidebar" aria-expanded="false">
                    <x-payment-icon name="menu" :size="20" />
                </button>
                <span class="breadcrumb-root">Workspace <span aria-hidden="true">/</span></span>
                <span id="current-location">Overview</span>
                <span id="sample-tag" class="sample-tag">Sample data</span>
            </div>
            <div class="topbar-actions">
                <button id="search-trigger" class="btn-ghost" type="button" onclick="window.SP.openCommandPalette()" aria-label="Search workspace">
                    <x-payment-icon name="search" :size="17" />
                    <span>Search workspace…</span><kbd>Ctrl K</kbd>
                </button>
                <button type="button" class="btn-ghost icon-button" onclick="window.SP.navigate('security')" aria-label="Security alerts" title="Security alerts">
                    <x-payment-icon name="bell" :size="19" />
                </button>
                <select id="account-selector" class="sp-select" aria-label="Select wallet" hidden>
                    <option value="">Loading wallets…</option>
                </select>
                <button id="sign-in" type="button" class="btn-ghost topbar-signin" onclick="window.SP.openLogin()">Sign in</button>
            </div>
        </header>

        <main id="content-area">
            @include('payments.overview')

            <!-- ══ TRANSACTIONS ═════════════════════════════════════════════ -->
            <div id="view-transactions" class="sp-view" style="display:none;">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                    <div>
                        <h1 class="text-page-title">Transaction history</h1>
                        <p class="text-meta" style="margin-top:1px;">Review payment records for the selected wallet</p>
                    </div>
                    <div style="display:flex;align-items:center;gap:4px;">
                        <select id="tx-filter-status" class="sp-select" style="width:auto;" onchange="window.SP.filterTransactions()" aria-label="Filter by status">
                            <option value="">All Status</option>
                            <option value="completed">Completed</option>
                            <option value="pending">Pending</option>
                            <option value="processing">Processing</option>
                            <option value="failed">Failed</option>
                            <option value="reversed">Reversed</option>
                        </select>
                        <button class="btn-ghost" style="padding:3px 8px;font-size:0.6875rem;" onclick="window.SP.refreshLedger()">
                            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                            Refresh
                        </button>
                    </div>
                </div>

                <section class="sp-card transaction-distribution" aria-labelledby="status-dist-title">
                    <div class="panel-heading">
                        <h2 id="status-dist-title">Status breakdown</h2>
                        <p id="status-dist-source">Current page</p>
                    </div>
                    <div class="telemetry-body" id="status-dist-body"></div>
                </section>
                <div class="sp-card-flush">
                    <div style="overflow-x:auto;">
                        <table class="sp-table" aria-label="Transaction ledger">
                            <thead>
                                <tr>
                                    <th>Transaction ID</th>
                                    <th>Sender</th>
                                    <th>Receiver</th>
                                    <th>Amount</th>
                                    <th>Currency</th>
                                    <th>Status</th>
                                    <th>Idempotency Key</th>
                                    <th>Created</th>
                                </tr>
                            </thead>
                            <tbody id="ledger-full-body">
                                <tr><td colspan="8" class="state-empty">Select an account to load transactions</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div id="tx-pagination" style="padding:6px 10px;border-top:1px solid var(--color-sp-border);display:flex;align-items:center;justify-content:space-between;">
                        <span id="tx-page-info" style="font-size:0.625rem;color:var(--color-sp-text-4);">—</span>
                        <div style="display:flex;gap:3px;">
                            <button id="tx-prev-btn" class="btn-ghost" style="padding:3px 8px;font-size:0.625rem;" onclick="window.SP.txPrevPage()" disabled>← Prev</button>
                            <button id="tx-next-btn" class="btn-ghost" style="padding:3px 8px;font-size:0.625rem;" onclick="window.SP.txNextPage()" disabled>Next →</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ══ TRANSFER ════════════════════════════════════════════════ -->
            <div id="view-transfer" class="sp-view" style="display:none;">
                <div style="max-width:620px;margin:0 auto;">
                    <div style="margin-bottom:12px;">
                        <h1 class="text-page-title">New Transfer</h1>
                    </div>

                    <!-- Step indicator -->
                    <div class="step-indicator" style="margin-bottom:16px;" aria-label="Transfer progress">
                        <div class="step-dot active" id="step-dot-1">1</div>
                        <div class="step-line"></div>
                        <div class="step-dot pending" id="step-dot-2">2</div>
                        <div class="step-line"></div>
                        <div class="step-dot pending" id="step-dot-3">3</div>
                        <div class="step-line"></div>
                        <div class="step-dot pending" id="step-dot-4">4</div>
                    </div>

                    <!-- Step 1: Draft -->
                    <div id="transfer-step-1" class="sp-card" style="padding:16px;">
                        <h2 class="text-heading" style="margin-bottom:12px;">Transfer Details</h2>

                        <div style="display:flex;flex-direction:column;gap:10px;">
                            <div>
                                <label for="tf-sender" style="display:block;font-size:0.625rem;font-weight:600;color:var(--color-sp-text-3);margin-bottom:3px;">Sender Account</label>
                                <select id="tf-sender" class="sp-select">
                                    <option value="">Select sender…</option>
                                </select>
                            </div>
                            <div>
                                <label for="tf-receiver" style="display:block;font-size:0.625rem;font-weight:600;color:var(--color-sp-text-3);margin-bottom:3px;">Receiver Account ID</label>
                                <input id="tf-receiver" type="text" class="sp-input text-mono" placeholder="UUID">
                                <button id="tf-demo-recipient" type="button" class="btn-ghost transfer-demo-recipient" hidden onclick="window.SP.useDemoRecipient()"></button>
                            </div>
                            <div style="display:grid;grid-template-columns:1fr 90px;gap:8px;">
                                <div>
                                    <label for="tf-amount" style="display:block;font-size:0.625rem;font-weight:600;color:var(--color-sp-text-3);margin-bottom:3px;">Amount</label>
                                    <input id="tf-amount" type="number" class="sp-input tabular-nums" placeholder="0.00" min="0.01" max="999999999.99" step="0.01">
                                </div>
                                <div>
                                    <label for="tf-currency" style="display:block;font-size:0.625rem;font-weight:600;color:var(--color-sp-text-3);margin-bottom:3px;">Currency</label>
                                    <select id="tf-currency" class="sp-select">
                                        <option value="USD">USD</option>
                                        <option value="EUR">EUR</option>
                                        <option value="GBP">GBP</option>
                                        <option value="IDR">IDR</option>
                                    </select>
                                </div>
                            </div>
                            <div>
                                <label for="tf-idem-key" style="display:block;font-size:0.625rem;font-weight:600;color:var(--color-sp-text-3);margin-bottom:3px;">Idempotency Key</label>
                                <div style="display:flex;gap:4px;">
                                    <input id="tf-idem-key" type="text" class="sp-input text-mono" style="font-size:0.625rem;" readonly>
                                    <button class="btn-ghost" style="flex-shrink:0;padding:4px;" onclick="window.SP.regenIdempotencyKey()" aria-label="Regenerate idempotency key">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                                    </button>
                                </div>
                                <p class="text-meta" style="margin-top:2px;">Retries of this request reuse the same key.</p>
                            </div>
                        </div>

                        <div id="transfer-draft-error" role="alert" style="display:none;margin-top:10px;padding:6px 10px;background:var(--color-sp-danger-soft);border:1px solid #EF444420;border-radius:5px;font-size:0.75rem;color:var(--color-sp-danger);"></div>

                        <button class="btn-primary" style="width:100%;margin-top:14px;" onclick="window.SP.transferReview()">Review Transfer →</button>
                    </div>

                    <!-- Step 2: Review -->
                    <div id="transfer-step-2" class="sp-card" style="padding:16px;display:none;">
                        <h2 class="text-heading" style="margin-bottom:12px;">Review & Confirm</h2>
                        <dl id="transfer-review-details" class="transfer-receipt-details"></dl>
                        <div style="padding:8px;background:var(--color-sp-primary-soft);border:1px solid #3B5BDB25;border-radius:5px;margin-bottom:12px;">
                            <div style="font-size:0.625rem;font-weight:600;color:var(--color-sp-primary);margin-bottom:1px;">Authentication</div>
                            <div style="font-size:0.6875rem;color:var(--color-sp-text-3);">Sanctum Bearer · Server-side account verification</div>
                        </div>
                        <div style="display:flex;gap:6px;">
                            <button class="btn-ghost" style="flex:1;" onclick="window.SP.transferBack()">← Back</button>
                            <button class="btn-primary" style="flex:2;" onclick="window.SP.transferSubmit()" id="transfer-confirm-btn">Confirm & Submit</button>
                        </div>
                    </div>

                    <!-- Step 3: Processing -->
                    <div id="transfer-step-3" style="display:none;">
                        <div class="sp-card" style="padding:20px;">
                            <p id="transfer-processing-label" role="status" style="font-size:0.75rem;color:var(--color-sp-text-3);text-align:center;"></p>
                        </div>
                    </div>

                    <!-- Step 4: Result -->
                    <div id="transfer-step-4" style="display:none;">
                        <div class="sp-card transfer-receipt">
                            <h2 id="transfer-result-title" class="text-heading" tabindex="-1">Transfer Receipt</h2>
                            <dl id="transfer-receipt-details" class="transfer-receipt-details" hidden></dl>
                            <p id="transfer-result-message" class="text-meta" role="status"></p>
                            <ol id="transfer-attempts" class="transfer-attempts" aria-label="API responses"></ol>
                        </div>
                        <div class="transfer-actions">
                            <button id="transfer-retry" type="button" class="btn-primary" onclick="window.SP.transferRetry()">Retry Same Request</button>
                            <button id="transfer-conflict" type="button" class="btn-ghost" hidden onclick="window.SP.transferConflict()">Try Changed Amount</button>
                            <button type="button" class="btn-ghost" onclick="window.SP.transferReset()">New Transfer</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ══ SECURITY ════════════════════════════════════════════════ -->
            <div id="view-security" class="sp-view" style="display:none;">
                <div style="margin-bottom:8px;">
                    <h1 class="text-page-title">Security center</h1>
                    <p class="text-meta" style="margin-top:1px;">Authentication, request integrity, and abuse prevention</p>
                </div>

                <section class="sp-card security-monitor" aria-labelledby="security-monitor-title">
                    <div class="panel-heading">
                        <div>
                            <h2 id="security-monitor-title">Alerts &amp; fraud signals</h2>
                            <p id="security-monitor-source">Payment alerts</p>
                        </div>
                        <span class="shield-icon"><x-payment-icon name="shield" :size="21" /></span>
                    </div>
                    <div id="security-monitor-alerts" class="risk-alerts"></div>
                </section>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                    <!-- Authentication -->
                    <div class="sp-card" style="padding:0;overflow:hidden;">
                        <div style="padding:8px 12px;border-bottom:1px solid var(--color-sp-border);">
                            <div class="text-heading" style="font-size:0.75rem;">Authentication</div>
                            <div class="text-meta" style="margin-top:1px;">Dual-channel auth: Bearer tokens + HMAC</div>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Interactive Users</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">Sanctum Bearer Token</span>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">M2M Clients</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">HMAC-SHA256 Signature</span>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Canonical Format</span>
                            <code class="text-mono" style="color:var(--color-sp-text-3);">clientId\ntimestamp\nnonce\nbody</code>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Comparison</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">Constant-time (hash_equals)</span>
                        </div>
                    </div>

                    <!-- Request Integrity -->
                    <div class="sp-card" style="padding:0;overflow:hidden;">
                        <div style="padding:8px 12px;border-bottom:1px solid var(--color-sp-border);">
                            <div class="text-heading" style="font-size:0.75rem;">Request Integrity</div>
                            <div class="text-meta" style="margin-top:1px;">Replay prevention and timestamp freshness</div>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Nonce Replay</span>
                            <span class="badge badge-success">✓ Prevented</span>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Nonce TTL</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">600 seconds</span>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Timestamp Window</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">±300 seconds</span>
                        </div>
                    </div>

                    <!-- Idempotency -->
                    <div class="sp-card" style="padding:0;overflow:hidden;">
                        <div style="padding:8px 12px;border-bottom:1px solid var(--color-sp-border);">
                            <div class="text-heading" style="font-size:0.75rem;">Idempotency</div>
                            <div class="text-meta" style="margin-top:1px;">Exactly-once transaction execution</div>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Strategy</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">Cache + DB Unique Constraint</span>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Cache TTL</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">86,400s (24h)</span>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">Conflict Detection</span>
                            <span style="font-size:0.75rem;color:var(--color-sp-text-2);">SHA-256 payload fingerprint</span>
                        </div>
                        <div class="control-row">
                            <span style="font-size:0.75rem;color:var(--color-sp-text-3);">TOCTOU Handling</span>
                            <span class="badge badge-success">✓ PostgreSQL fallback</span>
                        </div>
                    </div>

                    <!-- Rate Limiting -->
                    <div class="sp-card" style="padding:0;overflow:hidden;">
                        <div style="padding:8px 12px;border-bottom:1px solid var(--color-sp-border);">
                            <div class="text-heading" style="font-size:0.75rem;">Rate Limiting</div>
                            <div class="text-meta" style="margin-top:1px;">Per-IP throttling via Laravel middleware</div>
                        </div>
                        <div class="control-row">
                            <div>
                                <span style="font-size:0.75rem;color:var(--color-sp-text-2);">POST /auth/login</span>
                                <div class="text-meta">Brute-force protection</div>
                            </div>
                            <span class="badge badge-warning">5/min</span>
                        </div>
                        <div class="control-row">
                            <div>
                                <span style="font-size:0.75rem;color:var(--color-sp-text-2);">POST /transfers</span>
                                <div class="text-meta">Abuse + cost protection</div>
                            </div>
                            <span class="badge badge-info">30/min</span>
                        </div>
                        <div class="control-row">
                            <div>
                                <span style="font-size:0.75rem;color:var(--color-sp-text-2);">GET /accounts/*</span>
                                <div class="text-meta">Read endpoints</div>
                            </div>
                            <span class="badge badge-neutral">60/min</span>
                        </div>
                        <div class="control-row">
                            <div>
                                <span style="font-size:0.75rem;color:var(--color-sp-text-2);">GET /health</span>
                                <div class="text-meta">Monitoring probes</div>
                            </div>
                            <span class="badge badge-neutral">120/min</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ══ SYSTEM HEALTH ════════════════════════════════════════════ -->
            <div id="view-system" class="sp-view" style="display:none;">
                <div style="margin-bottom:8px;">
                    <h1 class="text-page-title">System Observability</h1>
                    <p class="text-meta" style="margin-top:1px;">Infrastructure components and runtime configuration</p>
                </div>

                <!-- Infrastructure Health Cards -->
                <div class="infra-grid" style="display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:8px;">
                    <!-- API Gateway Ingress -->
                    <div class="infra-card">
                        <div class="infra-card-header">
                            <span class="infra-card-title">API Gateway Ingress</span>
                            <span class="badge badge-success" id="infra-api-badge">Operational</span>
                        </div>
                        <div class="infra-card-metrics">
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Latency</span>
                                <span class="infra-metric-value"><span id="infra-api-latency">—</span></span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">P95</span>
                                <span class="infra-metric-value"><span id="infra-api-p95">—</span><span class="badge-demo">DEMO</span></span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Error Rate</span>
                                <span class="infra-metric-value"><span id="infra-api-error">—</span><span class="badge-demo">DEMO</span></span>
                            </div>
                        </div>
                    </div>

                    <!-- PostgreSQL Primary -->
                    <div class="infra-card">
                        <div class="infra-card-header">
                            <span class="infra-card-title">PostgreSQL Primary</span>
                            <span class="badge badge-success">Healthy</span>
                        </div>
                        <div class="infra-card-metrics">
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Engine</span>
                                <span class="infra-metric-value">PostgreSQL</span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Replication</span>
                                <span class="infra-metric-value"><span id="infra-pg-lag">4ms</span><span class="badge-demo">DEMO</span></span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Pool</span>
                                <span class="infra-metric-value"><span id="infra-pg-pool">42/120</span><span class="badge-demo">DEMO</span></span>
                            </div>
                        </div>
                    </div>

                    <!-- HMAC & Ingress Auth -->
                    <div class="infra-card">
                        <div class="infra-card-header">
                            <span class="infra-card-title">HMAC & Ingress Auth</span>
                            <span class="badge badge-success">Enforced</span>
                        </div>
                        <div class="infra-card-metrics">
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Algorithm</span>
                                <span class="infra-metric-value">SHA-256</span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Replay Defense</span>
                                <span class="infra-metric-value" style="color:var(--color-sp-success);">Active</span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Nonce TTL</span>
                                <span class="infra-metric-value">600s</span>
                            </div>
                        </div>
                    </div>

                    <!-- Idempotency Memory -->
                    <div class="infra-card">
                        <div class="infra-card-header">
                            <span class="infra-card-title">Idempotency Memory</span>
                            <span class="badge badge-success" id="infra-idem-badge">Active</span>
                        </div>
                        <div class="infra-card-metrics">
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Strategy</span>
                                <span class="infra-metric-value">Cache+DB</span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">Cache Hit</span>
                                <span class="infra-metric-value"><span id="infra-idem-hit">98.4%</span><span class="badge-demo">DEMO</span></span>
                            </div>
                            <div class="infra-metric-row">
                                <span class="infra-metric-label">TTL</span>
                                <span class="infra-metric-value">86,400s</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="system-telemetry">
                    <!-- Throughput Chart -->
                    <div class="telemetry-panel">
                        <div class="telemetry-header">
                            <div style="display:flex;align-items:center;gap:6px;">
                                <span class="text-heading" style="font-size:0.75rem;">Ingress Throughput & Processing Latency</span>
                                <span class="badge-demo">DEMO</span>
                            </div>
                            <div style="display:flex;align-items:center;gap:2px;">
                                <button class="telemetry-range-btn" data-range="1h" onclick="window.SP.setTelemetryRange('1h')">1h</button>
                                <button class="telemetry-range-btn active" data-range="24h" onclick="window.SP.setTelemetryRange('24h')">24h</button>
                                <button class="telemetry-range-btn" data-range="7d" onclick="window.SP.setTelemetryRange('7d')">7d</button>
                            </div>
                        </div>
                        <div class="telemetry-body">
                            <canvas id="throughput-chart" style="width:100%;height:140px;display:block;"></canvas>
                            <div style="display:flex;align-items:center;justify-content:space-between;margin-top:6px;">
                                <div style="display:flex;align-items:center;gap:12px;">
                                    <div style="display:flex;align-items:center;gap:4px;font-size:0.5625rem;color:var(--color-sp-text-3);">
                                        <span style="width:12px;height:2px;background:#3B82F6;border-radius:1px;"></span> TPS
                                        <span class="text-mono" style="color:var(--color-sp-text-2);" id="chart-tps-current">—</span>
                                    </div>
                                    <div style="display:flex;align-items:center;gap:4px;font-size:0.5625rem;color:var(--color-sp-text-3);">
                                        <span style="width:12px;height:2px;background:#F59E0B;border-radius:1px;"></span> P95
                                        <span class="text-mono" style="color:var(--color-sp-text-2);" id="chart-p95-current">—</span>
                                    </div>
                                </div>
                                <div style="display:flex;align-items:center;gap:8px;font-size:0.5625rem;color:var(--color-sp-text-4);">
                                    <span>Peak: <span class="text-mono" id="chart-tps-peak">—</span></span>
                                    <span>Avg: <span class="text-mono" id="chart-tps-avg">—</span></span>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>

                <div id="sys-grid" style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:8px;">
                    <!-- API -->
                    <div class="sp-card" style="padding:10px 12px;">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                            <span class="text-heading" style="font-size:0.75rem;">API Server</span>
                            <span id="sys-laravel-badge" class="badge badge-warning">Checking</span>
                        </div>
                        <div style="display:flex;flex-direction:column;gap:3px;">
                            <div class="detail-row"><span class="detail-label">Framework</span><span class="detail-value">Laravel 12</span></div>
                            <div class="detail-row"><span class="detail-label">PHP</span><span class="detail-value">8.2+</span></div>
                            <div class="detail-row"><span class="detail-label">Auth</span><span class="detail-value">Sanctum</span></div>
                            <div class="detail-row"><span class="detail-label">Latency</span><span class="detail-value" id="sys-api-latency-detail">—</span></div>
                        </div>
                    </div>

                    <!-- Database -->
                    <div class="sp-card" style="padding:10px 12px;">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                            <span class="text-heading" style="font-size:0.75rem;">Database</span>
                            <span class="badge badge-success">Healthy</span>
                        </div>
                        <div style="display:flex;flex-direction:column;gap:3px;">
                            <div class="detail-row"><span class="detail-label">Engine</span><span class="detail-value">PostgreSQL</span></div>
                            <div class="detail-row"><span class="detail-label">Locking</span><span class="detail-value">SELECT FOR UPDATE</span></div>
                            <div class="detail-row"><span class="detail-label">Isolation</span><span class="detail-value">Read Committed</span></div>
                            <div class="detail-row"><span class="detail-label">Ledger</span><span class="detail-value">Append-only</span></div>
                        </div>
                    </div>

                    <!-- Queue / Cache -->
                    <div class="sp-card" style="padding:10px 12px;">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                            <span class="text-heading" style="font-size:0.75rem;">Queue & Cache</span>
                            <span class="badge badge-neutral">Dev Mode</span>
                        </div>
                        <div style="display:flex;flex-direction:column;gap:3px;">
                            <div class="detail-row"><span class="detail-label">Queue</span><span class="detail-value">sync</span></div>
                            <div class="detail-row"><span class="detail-label">Cache</span><span class="detail-value">file</span></div>
                            <div class="detail-row"><span class="detail-label">Queue (prod)</span><span class="detail-value text-meta">RabbitMQ (planned)</span></div>
                            <div class="detail-row"><span class="detail-label">Cache (prod)</span><span class="detail-value text-meta">Redis (planned)</span></div>
                        </div>
                    </div>
                </div>

                <!-- API Endpoints -->
                <div class="sp-card-flush">
                    <div style="padding:8px 12px;border-bottom:1px solid var(--color-sp-border);">
                        <span class="text-heading" style="font-size:0.75rem;">API Endpoints</span>
                    </div>
                    <table class="sp-table">
                        <thead>
                            <tr>
                                <th>Method</th>
                                <th>Endpoint</th>
                                <th>Auth</th>
                                <th>Rate Limit</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><span class="badge badge-success">GET</span></td>
                                <td class="text-mono">/api/v1/health</td>
                                <td style="color:var(--color-sp-text-3);">None</td>
                                <td>120/min</td>
                                <td><span id="sys-health-status" class="badge badge-warning">—</span></td>
                            </tr>
                            <tr>
                                <td><span class="badge badge-info">POST</span></td>
                                <td class="text-mono">/api/v1/auth/login</td>
                                <td style="color:var(--color-sp-text-3);">None</td>
                                <td>5/min</td>
                                <td><span class="badge badge-success">Active</span></td>
                            </tr>
                            <tr>
                                <td><span class="badge badge-info">POST</span></td>
                                <td class="text-mono">/api/v1/transfers</td>
                                <td style="color:var(--color-sp-text-3);">HMAC / Bearer</td>
                                <td>30/min</td>
                                <td><span class="badge badge-success">Active</span></td>
                            </tr>
                            <tr>
                                <td><span class="badge badge-success">GET</span></td>
                                <td class="text-mono">/api/v1/accounts</td>
                                <td style="color:var(--color-sp-text-3);">Bearer</td>
                                <td>60/min</td>
                                <td><span class="badge badge-success">Active</span></td>
                            </tr>
                            <tr>
                                <td><span class="badge badge-success">GET</span></td>
                                <td class="text-mono">/api/v1/accounts/{id}/balance</td>
                                <td style="color:var(--color-sp-text-3);">Bearer</td>
                                <td>60/min</td>
                                <td><span class="badge badge-success">Active</span></td>
                            </tr>
                            <tr>
                                <td><span class="badge badge-success">GET</span></td>
                                <td class="text-mono">/api/v1/accounts/{id}/transactions</td>
                                <td style="color:var(--color-sp-text-3);">Bearer</td>
                                <td>60/min</td>
                                <td><span class="badge badge-success">Active</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

        </main>
    </div>
</div>

<!-- Transaction Detail Drawer -->
<dialog id="detail-drawer" class="detail-drawer" aria-label="Transaction details">
    <div style="padding:10px 14px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--color-sp-border);flex-shrink:0;">
        <span class="text-heading" style="font-size:0.75rem;">Transaction Detail</span>
        <button class="btn-ghost" style="padding:3px;border:none;" onclick="window.SP.closeDrawer()" aria-label="Close">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
    </div>
    <div id="detail-drawer-content" style="flex:1;overflow-y:auto;">
        <!-- Populated by JS -->
    </div>
</dialog>

<!-- Command Palette -->
<dialog id="command-palette" aria-label="Find a workspace page">
    <div class="palette-box">
        <div style="display:flex;align-items:center;gap:6px;padding:8px 12px;border-bottom:1px solid var(--color-sp-border);">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--color-sp-text-4)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input id="palette-input" type="text" placeholder="Find a page or payment ID…" style="flex:1;background:transparent;border:none;outline:none;color:var(--color-sp-text);font-size:0.8125rem;font-family:inherit;" oninput="window.SP.paletteSearch(this.value)" aria-label="Search">
            <button onclick="window.SP.closeCommandPalette()" class="btn-ghost" style="padding:1px 5px;font-size:0.5625rem;border:none;">ESC</button>
        </div>
        <div id="palette-results" style="padding:4px;max-height:260px;overflow-y:auto;" ></div>
    </div>
</dialog>

<!-- Toast -->
<div id="toast-container" role="status" aria-live="polite"></div>

</body>
</html>
