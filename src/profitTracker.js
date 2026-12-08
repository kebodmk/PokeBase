document.addEventListener('DOMContentLoaded', () => {
    // 1. Select the canvas element
    const canvas = document.getElementById('myLineChart');
    if (!canvas) return;

    // 2. Extract and decode the JSON arrays from the data attributes
    const chartLabels = JSON.parse(canvas.getAttribute('data-labels'));
    const chartData = JSON.parse(canvas.getAttribute('data-values'));

    const money = new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD'
    });
    // 3. Initialize the Chart.js line graph
    const ctx = canvas.getContext('2d');
    const chart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: chartLabels,
            datasets: [{
                label: 'Total Card Value',
                data: chartData,
                borderColor: 'rgba(54, 162, 235, 1)',
                backgroundColor: 'rgba(54, 162, 235, 0.2)',
                borderWidth: 2,
                tension: 0.3,
                fill: true
            }]
        },
        options: {
            responsive: true,
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        callback: value => money.format(value)
                    }
                }
            }
        }
    });

    // Re-filter the chart 0.5s after the user stops typing
    const filterForm = document.getElementById('chartFilterForm');
    if (!filterForm) return;

    let debounceTimer;
    let latestRequest = 0;

    async function refreshChart() {
        const requestId = ++latestRequest;
        const url = new URL(window.location.href);
        for (const [name, value] of new FormData(filterForm)) {
            if (value === '') url.searchParams.delete(name);
            else url.searchParams.set(name, value);
        }

        try {
            const res = await fetch(url, { credentials: 'include' });
            if (!res.ok || requestId !== latestRequest) return;

            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            const newCanvas = doc.getElementById('myLineChart');
            if (!newCanvas || requestId !== latestRequest) return;

            chart.data.labels = JSON.parse(newCanvas.getAttribute('data-labels'));
            chart.data.datasets[0].data = JSON.parse(newCanvas.getAttribute('data-values'));
            chart.update();

            // Keep the URL and the card search's hidden filter fields in sync
            history.replaceState(null, '', url);
            const searchForm = document.getElementById('searchForm');
            if (searchForm) {
                for (const name of ['date', 'total_value']) {
                    let hidden = searchForm.querySelector(`input[type="hidden"][name="${name}"]`);
                    const value = url.searchParams.get(name) ?? '';
                    if (!hidden && value !== '') {
                        hidden = document.createElement('input');
                        hidden.type = 'hidden';
                        hidden.name = name;
                        searchForm.appendChild(hidden);
                    }
                    if (hidden) hidden.value = value;
                }
            }
        } catch (err) {
            console.error('Chart refresh failed:', err);
        }
    }

    filterForm.addEventListener('input', () => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(refreshChart, 150);
    });

    // Enter applies the filter right away instead of reloading the page
    filterForm.addEventListener('submit', (e) => {
        e.preventDefault();
        clearTimeout(debounceTimer);
        refreshChart();
    });
});
const addBtn = document.getElementById('updateInventoryBtn');
const addError = document.getElementById('updateInventoryError');

function showAddError(message) {
    if (!addError) return;
    addError.textContent = message;
    addError.hidden = false;
}

if (addBtn) {
    addBtn.addEventListener('click', async () => {
        if (addBtn.disabled) return;
        addBtn.disabled = true;

        const url = new URL('./api/inventory_tracker/add', window.location.href).href;
        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'include',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({})
            });

            const data = await res.json().catch(() => ({}));

            if (!res.ok) {
                console.error('Add entry failed:', res.status, data);
                showAddError(data.message || 'Unable to update inventory.');
                // Already done today: keep the button off. Other errors: allow a retry.
                addBtn.disabled = res.status === 409;
                return;
            }

            console.log('Added:', data);
            window.location.reload();
        } catch (err) {
            console.error('Add entry failed:', err);
            showAddError('Unable to update inventory. Check your connection and try again.');
            addBtn.disabled = false;
        }
    });
}