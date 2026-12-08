const searchBar = document.getElementById('search-bar');
const setNumSearch = document.getElementById('set-num-search');
const setFilter = document.getElementById('sets-select');
const printFilter = document.getElementById('prints-select');
const resultsDiv = document.getElementById('results');

let debounceTimer;
let controller = new AbortController();

// page defaults to 1, so any new search or filter change starts at the first page.
// Resolves to true once these results are showing, or false if the search was
// replaced by a newer one or failed.
function runSearch(page = 1) {
    const query = searchBar.value.trim();
    const set_num = setNumSearch.value.trim();

    // Cancel any request still in flight so an old, slow response
    // can't overwrite a newer one.
    controller.abort();
    controller = new AbortController();

    const params = new URLSearchParams({
        query: query,
        set_num: set_num,
        set: setFilter.value,
        printing: printFilter.value,
        page: page
    });

    return fetch('search.php?' + params.toString(), { signal: controller.signal })
        .then(response => response.text())
        .then(data => {
            resultsDiv.innerHTML = data;
            return true;
        })
        .catch(error => {
            if (error.name !== 'AbortError') {
                console.error('Error fetching results:', error);
            }
            return false;
        });
}

// Search right away instead of waiting out the typing delay (used after a scan).
async function searchNow() {
    clearTimeout(debounceTimer);
    return runSearch(1);
}

// Text boxes are debounced so we don't fire a request on every keystroke.
// Typing always goes back to page 1.
searchBar.addEventListener('input', () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => runSearch(1), 300);
});

setNumSearch.addEventListener('input', () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => runSearch(1), 300);
});

// Dropdowns are single clicks, so refresh immediately.
setFilter.addEventListener('change', () => runSearch(1));
printFilter.addEventListener('change', () => runSearch(1));

resultsDiv.addEventListener('click', (e) => {
    // Page buttons
    const pageBtn = e.target.closest('.page-btn');
    if (pageBtn) {
        if (!pageBtn.disabled) {
            runSearch(parseInt(pageBtn.dataset.page, 10)).then(() => {
                resultsDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        }
        return;
    }

    // Clicking anywhere on a result row opens the card
    const row = e.target.closest('.search-item');
    if (!row || e.target.closest('a')) return;
    window.location.href = row.querySelector('a').href;
});

// Show the first page of the inventory before anything is typed.
runSearch(1);