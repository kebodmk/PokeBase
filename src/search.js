const searchBar = document.getElementById('search-bar');
const setNumSearch = document.getElementById('set-num-search');
const setFilter = document.getElementById('sets-select');
const printFilter = document.getElementById('prints-select');
const resultsDiv = document.getElementById('results');

let debounceTimer;
let controller = new AbortController();

function runSearch() {
    const query = searchBar.value.trim();
    const set_num = setNumSearch.value.trim();

    // Cancel any request still in flight so an old, slow response
    // can't overwrite a newer one.
    controller.abort();
    controller = new AbortController();

    const params = new URLSearchParams({
        query: query,
        set_num : set_num,
        set: setFilter.value,
        printing: printFilter.value
    });

    // Resolves to true once these results are showing, or false if the search was
    // replaced by a newer one or failed.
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
    return runSearch();
}

// Text box is debounced so we don't fire a request on every keystroke.
searchBar.addEventListener('input', () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(runSearch, 300);
});

// Dropdowns are single clicks, so refresh immediately.
setNumSearch.addEventListener('input', () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(runSearch, 300);
});

// Clicking anywhere on a result row opens the card
resultsDiv.addEventListener('click', (e) => {
    const row = e.target.closest('.search-item');
    if (!row || e.target.closest('a')) return;
    window.location.href = row.querySelector('a').href;
});

setFilter.addEventListener('change', runSearch);
printFilter.addEventListener('change', runSearch);

// Show the full inventory before anything is typed.
runSearch();