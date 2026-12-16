<div id="view-overview" class="sp-view payment-overview" aria-labelledby="overview-title">
    <div class="overview-hero">
        <div>
            <h1 id="overview-title" class="text-page-title">Payment overview</h1>
            <p>Track balances, payment activity, and risk in one place.</p>
        </div>
        <button type="button" class="btn-primary" onclick="window.SP.navigate('transfer')">
            <x-payment-icon name="plus" :size="18" /> New transfer
        </button>
    </div>

    <div class="summary-grid">
        <section class="sp-card summary-card summary-wallet" aria-labelledby="wallet-title">
            <div class="summary-label">
                <span class="summary-icon"><x-payment-icon name="wallet" :size="18" /></span>
                <h2 id="wallet-title">Wallet balance</h2>
            </div>
            <strong id="kpi-balance" class="summary-value">—</strong>
            <p id="kpi-balance-sub">Select an account</p>
        </section>
        <section class="sp-card summary-card" aria-labelledby="volume-title">
            <div class="summary-label">
                <span class="summary-icon"><x-payment-icon name="chart" :size="18" /></span>
                <h2 id="volume-title">Settled volume</h2>
            </div>
            <strong id="kpi-volume" class="summary-value">—</strong>
            <p id="kpi-volume-sub">Waiting for transactions</p>
        </section>
        <section class="sp-card summary-card" aria-labelledby="count-title">
            <div class="summary-label">
                <span class="summary-icon"><x-payment-icon name="transactions" :size="18" /></span>
                <h2 id="count-title">Transactions</h2>
            </div>
            <strong id="kpi-ops-count" class="summary-value">—</strong>
            <p id="kpi-ops-sub">Waiting for transactions</p>
        </section>
    </div>

    <div class="insight-grid">
        <section class="sp-card analytics-card" aria-labelledby="activity-title">
            <div class="panel-heading">
                <div>
                    <h2 id="activity-title">Payment activity</h2>
                    <p id="activity-source">Completed payments over time</p>
                </div>
                <select id="activity-range" class="sp-select" aria-label="Payment activity date range">
                    <option value="7">Last 7 days</option>
                    <option value="14">Last 14 days</option>
                    <option value="30">Last 30 days</option>
                </select>
            </div>
            <div class="activity-legend" aria-hidden="true">
                <span><i class="legend-in"></i> Incoming</span>
                <span><i class="legend-out"></i> Outgoing</span>
            </div>
            <div id="activity-chart" class="activity-chart">
                <div class="state-empty">Waiting for payment activity</div>
            </div>
        </section>

        <section class="sp-card risk-card" aria-labelledby="risk-title">
            <div class="panel-heading">
                <div>
                    <h2 id="risk-title">Security &amp; fraud</h2>
                    <p id="risk-source">Payment alerts</p>
                </div>
                <span class="shield-icon"><x-payment-icon name="shield" :size="21" /></span>
            </div>
            <div id="risk-alerts" class="risk-alerts"></div>
            <button type="button" class="risk-link" onclick="window.SP.navigate('security')">
                Open security center <x-payment-icon name="arrow" :size="16" />
            </button>
        </section>
    </div>

    <section class="sp-card-flush recent-card" aria-labelledby="recent-title">
        <div class="panel-heading">
            <div>
                <h2 id="recent-title">Recent transactions</h2>
                <p id="recent-source">Latest activity for your selected wallet</p>
            </div>
            <button type="button" class="btn-ghost" onclick="window.SP.navigate('transactions')">
                View history <x-payment-icon name="arrow" :size="16" />
            </button>
        </div>
        <div class="table-wrap">
            <table class="sp-table recent-table" aria-label="Recent transactions">
                <thead>
                    <tr><th scope="col">Transaction</th><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Amount</th></tr>
                </thead>
                <tbody id="ledger-overview-body">
                    <tr><td colspan="4" class="state-empty">Select an account to view transactions</td></tr>
                </tbody>
            </table>
        </div>
    </section>
</div>
