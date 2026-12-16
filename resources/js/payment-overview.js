const SAMPLE_WALLET = 'sample-usd';
const DAY_LABEL = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric' });

export function sampleWorkspace() {
    const incoming = [3980, 6240, 5340, 8620, 7120, 9860, 8270];
    const outgoing = [2640, 3420, 3115, 4790, 3790, 5350, 4100];
    const customers = ['Studio North', 'Aster Labs', 'Meridian Co.', 'Fieldwork', 'Atlas Supply'];
    const vendors = ['Harbor Studio', 'Arc Logistics', 'Forma Cloud', 'Pioneer Media'];
    const transactions = [];

    for (let offset = 0; offset < 30; offset++) {
        const day = new Date();
        day.setDate(day.getDate() - offset);
        const pattern = (36 - offset) % 7;
        const add = (direction, amount, status, counterparty, hour) => {
            const id = String(842100 + transactions.length);
            day.setHours(hour, 15, 0, 0);
            transactions.push({
                id: `sp${id}`,
                idempotency_key: `sample-${id}`,
                created_at: day.toISOString(),
                currency: 'USD',
                amount: amount.toFixed(2),
                status,
                counterparty,
                sender_id: direction === 'out' ? SAMPLE_WALLET : 'sample-external',
                receiver_id: direction === 'in' ? SAMPLE_WALLET : 'sample-external',
            });
        };
        add('in', incoming[pattern] + 50.50, 'completed', customers[offset % customers.length], 10);
        add('out', outgoing[pattern] + 24, 'completed', vendors[offset % vendors.length], 9);
        if (offset === 0) add('out', 1280, 'pending', 'Ridgeway Partners', 8);
        if (offset === 1) add('out', 340, 'failed', 'Westline Services', 8);
    }

    return {
        wallet: { id: SAMPLE_WALLET, currency: 'USD', balance: '84260.50', is_active: true },
        transactions,
    };
}

export function renderActivity(element, transactions, wallet, days, formatMoney) {
    if (!wallet || !transactions.some(tx => tx.status === 'completed')) {
        element.innerHTML = '<p class="state-empty">No completed payments to chart.</p>';
        return;
    }

    const step = days === 7 ? 1 : days === 14 ? 2 : 5;
    const start = new Date();
    start.setHours(0, 0, 0, 0);
    start.setDate(start.getDate() - days + 1);
    const dateAt = offset => {
        const date = new Date(start);
        date.setDate(date.getDate() + offset);
        return date;
    };
    const groups = Array.from({ length: days / step }, (_, index) => ({
        start: dateAt(index * step),
        end: dateAt((index + 1) * step),
        incoming: 0,
        outgoing: 0,
    }));

    let includesPayments = false;
    for (const tx of transactions) {
        if (tx.status !== 'completed') continue;
        const date = new Date(tx.created_at);
        const group = groups.find(item => date >= item.start && date < item.end);
        if (!group) continue;

        includesPayments = true;
        const direction = tx.sender_id === wallet.id ? 'outgoing' : 'incoming';
        group[direction] += Number(tx.amount);
    }
    if (!includesPayments) {
        element.innerHTML = '<p class="state-empty">No completed payments in this date range.</p>';
        return;
    }

    const max = Math.max(...groups.flatMap(({ incoming, outgoing }) => [incoming, outgoing]));
    const unit = 10 ** Math.floor(Math.log10(max || 1));
    const tick = Math.ceil(max / (4 * unit / 2)) * unit / 2 || 1;
    const ceiling = tick * 4;
    const compact = new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 2 });
    const axis = Array.from({ length: 5 }, (_, i) => compact.format((4 - i) * tick));

    element.innerHTML = `
        <span class="sr-only">Completed payment totals in ${wallet.currency}</span>
        <div class="chart-axis" aria-hidden="true">${axis.map(value => `<span>${value}</span>`).join('')}</div>
        <div class="chart-gridlines" aria-hidden="true">${axis.map(() => '<span></span>').join('')}</div>
        <ul class="chart-groups" role="list">${groups.map(group => {
            const startLabel = DAY_LABEL.format(group.start);
            const endLabel = DAY_LABEL.format(new Date(group.end.getTime() - 1));
            const dates = step === 1 ? startLabel : `${startLabel} to ${endLabel}`;
            const summary = `${dates}. Incoming ${formatMoney(group.incoming, wallet.currency)}. Outgoing ${formatMoney(group.outgoing, wallet.currency)}.`;
            return `<li class="chart-group" title="${summary}">
                <span class="sr-only">${summary}</span>
                <span class="chart-bars" aria-hidden="true">
                    <i class="legend-in" style="--bar-height:${group.incoming / ceiling * 100}%"></i>
                    <i class="legend-out" style="--bar-height:${group.outgoing / ceiling * 100}%"></i>
                </span>
                <span class="chart-date" aria-hidden="true">${startLabel}</span>
            </li>`;
        }).join('')}</ul>`;
}
