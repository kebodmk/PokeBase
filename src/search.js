const searchBar = document.getElementById('search-bar');
const setNumSearch = document.getElementById('set-num-search');
const setFilter = document.getElementById('sets-select');
const printFilter = document.getElementById('prints-select');
const resultsDiv = document.getElementById('results');

// Auto-fill
const AUTO_FILL_AT = 3;

// Each field and the data- attribute on a result row that feeds it
const FIELDS = [
    { el: searchBar,    key: 'name' },
    { el: setNumSearch, key: 'setNum' },
    { el: setFilter,    key: 'set' },
    { el: printFilter,  key: 'printing' }
];

const autoFilled = new Set();   // fields filled by the code, not by the user
let debounceTimer;
let controller = new AbortController();

// 0/39 -> 000/039. Anything that isn't number/number is only trimmed.
function padSetNum(value) {
    return value.trim().replace(
        /^(\d+)\s*\/\s*(\d+)$/,
        (match, a, b) => a.padStart(3, '0') + '/' + b.padStart(3, '0')
    );
}

// autoFill is null for no filling, or { source, completeName }.
// true if results show, false if the search was replaced or failed.
function runSearch(page = 1, autoFill = null) {
    const query = searchBar.value.trim();
    const set_num = setNumSearch.value.trim();

    // Cancel slow responses
    controller.abort();
    controller = new AbortController();

    const params = new URLSearchParams({
        query: query,
        set_num: set_num,
        set: setFilter.value,
        printing: printFilter.value,
        page: page
    });

    const { signal } = controller;
    const load = () => fetch('search.php?' + params.toString(), { signal })
        .then(response => response.text());

    return load()
        .then(data => {
            // Nothing found as typed: try again right away with the zeros added
            const padded = padSetNum(set_num);
            if (padded !== set_num && data.includes("class='no-results'")) {
                params.set('set_num', padded);
                return load();
            }
            return data;
        })
        .then(data => {
            resultsDiv.innerHTML = data;

            // Don't fill if the user kept typing while this request was out
            const unchanged = searchBar.value.trim() === query
                && padSetNum(setNumSearch.value) === padSetNum(set_num);
            if (autoFill && unchanged) {
                fillFromResults(autoFill);
            }
            return true;
        })
        .catch(error => {
            if (error.name !== 'AbortError') {
                console.error('Error fetching results:', error);
            }
            return false;
        });
}

function fillFromResults({ source, completeName }) {
    const total = Number(resultsDiv.querySelector('[data-total]')?.dataset.total ?? 0);
    if (total === 0 || total > AUTO_FILL_AT) return;

    const rows = [...resultsDiv.querySelectorAll('.search-item')];

    for (const { el, key } of FIELDS) {
        const values = new Set(rows.map(row => row.dataset[key]));
        const [value] = values;
        if (values.size !== 1 || !value) continue;   // the cards differ, or it's blank

        if (el === searchBar && el === document.activeElement) {
            // The user is in the name box: finish the word and highlight the added part, so that continuing to type simply replaces it
            const typed = el.value;
            if (source === el && !completeName) continue;   // they're deleting
            if (!value.toLowerCase().startsWith(typed.toLowerCase())) continue;
            if (value.length === typed.length) continue;

            el.value = value;
            el.setSelectionRange(typed.length, value.length);
            autoFilled.add(el);
        } else if (el !== source && el.value === '') {
            el.value = value;
            autoFilled.add(el);
        }
    }
}

// drops auto-filled stuff once user changes a field
function userChanged(source) {
    autoFilled.delete(source);
    autoFilled.forEach(el => { el.value = ''; });
    autoFilled.clear();
}

// Search right away instead of waiting out the typing delay (used after a scan).
async function searchNow() {
    clearTimeout(debounceTimer);
    autoFilled.clear();   // the scanner has just set the fields itself
    return runSearch(1, { source: null, completeName: false });
}

// Text boxes are debounced so we don't fire a request on every keystroke.
// Typing always goes back to page 1.
[searchBar, setNumSearch].forEach(box => {
    box.addEventListener('input', e => {
        userChanged(box);
        const deleting = e.inputType?.startsWith('delete') ?? false;

        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
            // Never auto-fill while the user is erasing
            runSearch(1, deleting ? null : { source: box, completeName: true });
        }, 300);
    });
});

// When the user leaves the set number box, show it padded: 0/39 -> 000/039.
// Only if that is what's showing, so a half-typed 9/3 isn't turned into 009/003.
setNumSearch.addEventListener('blur', () => {
    const padded = padSetNum(setNumSearch.value);
    const rows = [...resultsDiv.querySelectorAll('.search-item')];
    if (rows.length && rows.every(row => row.dataset.setNum === padded)) {
        setNumSearch.value = padded;
    }
});

// Dropdowns are single clicks, so refresh immediately.
[setFilter, printFilter].forEach(select => {
    select.addEventListener('change', () => {
        userChanged(select);
        runSearch(1, { source: select, completeName: false });
    });
});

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