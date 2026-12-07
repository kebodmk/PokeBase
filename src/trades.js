const form = document.getElementById('trade-form');
const template = document.getElementById('card-template');
const completeButton = document.getElementById('complete-transaction');
const updatePricesButton = document.getElementById('update-prices');
const tradeStatus = document.getElementById('trade-status');
const cardsOnly = form.elements.cards_only;
const moneyInputs = [form.elements.incoming_money, form.elements.outgoing_money];

const CARD_SEARCH_URL = 'api/cards/search';
const IMAGE_UPDATE_URL = 'api/cards/update-image';
const JUSTTCG_URL = 'api/just_tcg/index.php';
const TRADE_PRICE_URL = `${JUSTTCG_URL}?route=trade_price`;
const TRADE_LOOKUP_URL = `${JUSTTCG_URL}?route=trade_lookup`;
const DAY_MS = 24 * 60 * 60 * 1000;
const MONEY_PATTERN = /^\d+(\.\d{1,2})?$/;
const usd = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

// Per completed card: { values, source, cardId }
//   values = the card's form fields, used again when its price is synced
//   source = where the shown price came from: { price (number|null), priceDate, fromApi, matched, company }
//   cardId = database card_id of an outgoing card, so the same inventory card is not sold twice
//   photo  = the scanned picture of the card (a Blob) or null, saved to the card after the trade completes
const cardState = new WeakMap();

// Per Add Card form filled in by a scan: { blob, name, setNum } = the photo and what the scan read.
// A photo only follows the card when it is added (see photoFor), and is saved after the trade completes.
const scanPhotos = new WeakMap();
let cardIndex = 0;
let pendingPriceRequests = 0;

function completedCards(root = form) {
    return [...root.querySelectorAll('.trade-card:not(.editing)')];
}

// "8/108" => "008/108", "19" => "019". Numeric parts are padded to 3 digits; parts with
// letters (TG01/TG30, SWSH050) are only uppercased. Same rule as normalizeSetNumber() in includes/trade_options.php
function normalizeSetNumber(value) {
    const setNumber = value.replace(/\s+/g, '').toUpperCase();
    const parts = setNumber.split('/');
    if (parts.length > 2) {
        return setNumber;
    }
    return parts.map(part => /^\d+$/.test(part) ? (part.replace(/^0+/, '') || '0').padStart(3, '0') : part).join('/');
}

function today() {
    return new Date().toLocaleDateString('en-CA'); // YYYY-MM-DD
}

function updateCompleteButton() {
    completeButton.disabled = form.querySelector('.trade-card.editing') !== null || pendingPriceRequests > 0;
}

function updateMoney() {
    const filled = moneyInputs.find(input => input.value.trim() !== '');
    moneyInputs.forEach(input => {
        input.disabled = cardsOnly.checked || (filled !== undefined && filled !== input);
        input.required = !input.disabled;
    });
}

function showStatus(className, text) {
    tradeStatus.className = className;
    tradeStatus.textContent = text;
}

function moneyValue(input) {
    const value = input.value.trim();
    return MONEY_PATTERN.test(value) ? Number(value) : null;
}

// Each column total = its card prices + its money field. Blank or invalid amounts count as 0.
function updateTotals() {
    document.querySelectorAll('.trade-column').forEach(column => {
        const money = column.dataset.recieved === '1' ? form.elements.incoming_money : form.elements.outgoing_money;
        let total = completedCards(column).reduce((sum, card) => sum + (moneyValue(card.querySelector('.price-input')) ?? 0), 0);

        if (!money.disabled) {
            total += moneyValue(money) ?? 0;
        }
        column.querySelector('.column-total output').value = usd.format(total);

        // Incoming only: the total scaled to common offer percentages
        column.querySelectorAll('.offer-values output').forEach(output => {
            output.value = usd.format(total * Number(output.dataset.percent) / 100);
        });
    });
}

function isPriceStale(card) {
    return Date.now() - Number(card.dataset.pricedAt) >= DAY_MS;
}

// Enables sync buttons and Update Prices only for prices at least 24 hours old
function refreshPriceControls() {
    const cards = completedCards();
    const busy = pendingPriceRequests > 0;

    cards.forEach(card => {
        const button = card.querySelector('.sync-price');
        const stale = isPriceStale(card);
        button.disabled = busy || !stale;
        button.title = stale ? 'Fetch the current price from JustTCG' : 'Price synced within 24 hours';
    });

    const anyStale = cards.some(isPriceStale);
    updatePricesButton.disabled = busy || !anyStale;
    updatePricesButton.title = cards.length === 0 ? 'Add a card to update prices'
        : anyStale ? 'Fetch current JustTCG prices for cards priced over 24 hours ago'
        : 'All prices synced within 24 hours';
}

function refreshPage() {
    updateCompleteButton();
    updateTotals();
    refreshPriceControls();
}

async function readJson(response) {
    return response.json().catch(() => ({}));
}

// Same matching rule as complete_trade.php: exact name, and no condition on graded cards / no grade on raw ones.
// The set is optional. Outgoing cards only match cards still in inventory, skipping card_ids already used
// by other outgoing cards. Returns { available, count } where count is how many matched before skipping.
async function findDatabaseCards(values, outgoingExcludeIds = null) {
    const graded = values.card_type === 'graded';
    const params = new URLSearchParams({
        name: values.name,
        set: values.set,
        set_num: values.set_num,
        lang: values.lang,
        printing: values.printing,
    });
    params.set(graded ? 'grade' : 'condition', graded ? String(parseFloat(values.grade)) : values.condition);
    if (outgoingExcludeIds !== null) {
        params.set('in_inventory', '1');
    }

    const result = await readJson(await fetch(`${CARD_SEARCH_URL}?${params}`, { credentials: 'same-origin' }));
    if (result.success !== true) {
        throw new Error('Unable to look up the card in the database.');
    }

    const name = values.name.toLowerCase();
    const matches = result.cards.filter(row => row.name.toLowerCase() === name && (graded ? row.condition : row.grade) === null);
    const excluded = outgoingExcludeIds ?? [];

    return {
        available: matches.filter(row => !excluded.includes(Number(row.card_id))),
        count: matches.length,
    };
}

// Graded cards can come back with price null when the default company has no listing for that grade
async function fetchTcgPrice(values) {
    const body = new FormData();
    Object.entries(values).forEach(([key, value]) => body.append(key, value));

    const result = await readJson(await fetch(TRADE_PRICE_URL, { method: 'POST', body, credentials: 'same-origin' }));
    if (result.success !== true) {
        throw new Error(result.error ?? 'Unable to get a price from JustTCG.');
    }

    return {
        price: result.price === null ? null : Number(result.price),
        priceDate: result.price_date,
        fromApi: true,
        matched: result.matched,
        company: result.grading_company,
    };
}

// Every JustTCG card matching the name + set number (set optional), with raw variants and prices
async function lookupTcgCards(values) {
    const body = new FormData();
    ['name', 'set_num', 'set', 'lang'].forEach(key => body.append(key, values[key]));

    const result = await readJson(await fetch(TRADE_LOOKUP_URL, { method: 'POST', body, credentials: 'same-origin' }));
    if (result.success !== true) {
        throw new Error(result.error ?? 'Unable to search JustTCG.');
    }
    return result;
}

// Shows a list of choices in the card form and waits for one. Resolves to the chosen value,
// or null when the employee goes back to change the card details instead.
function chooseOption(card, prompt, options) {
    const box = card.querySelector('.card-choices');
    const confirm = card.querySelector('.confirm-card');

    return new Promise(resolve => {
        const done = value => {
            box.hidden = true;
            box.replaceChildren();
            confirm.hidden = false;
            card.inert = true;
            resolve(value);
        };

        const heading = document.createElement('p');
        heading.textContent = prompt;

        const buttons = options.map(({ label, value }) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.addEventListener('click', () => done(value));
            return button;
        });

        const back = document.createElement('button');
        back.type = 'button';
        back.textContent = 'None of these: back to card details';
        back.addEventListener('click', () => done(null));

        box.replaceChildren(heading, ...buttons, back);
        box.hidden = false;
        confirm.hidden = true;
        card.inert = false;
        buttons[0].focus();
    });
}

// Puts a chosen set / printing / condition into the card's values and form fields
function applyChoice(card, values, changes) {
    Object.entries(changes).forEach(([key, value]) => {
        values[key] = value;
        const field = card.querySelector(`[data-field="${key}"]`);
        if (field) {
            field.value = value;
        }
    });
}

function tcgOptionLabel(option) {
    return [
        option.card.set,
        `${option.card.name} ${option.card.number}`,
        option.printing,
        option.condition,
        option.price === null ? null : usd.format(option.price),
    ].filter(part => part !== null).join(' · ');
}

// A card not in the database: search JustTCG by name + set number. One exact match fills in
// the card; several sets or variants, or none matching the chosen printing / condition, ask the
// employee to pick. Graded cards pick the set and printing, then get the graded price.
// Resolves to the price source, or null when the employee went back.
async function resolveFromTcg(card, values) {
    const graded = values.card_type === 'graded';
    const result = await lookupTcgCards(values);

    const options = result.cards.flatMap(tcgCard => graded
        ? [...new Set(tcgCard.variants.map(variant => variant.printing))]
            .map(printing => ({ card: tcgCard, printing, condition: null, price: null }))
        : tcgCard.variants
            .filter(variant => variant.price !== null)
            .map(variant => ({ card: tcgCard, ...variant })));

    if (options.length === 0) {
        throw new Error('JustTCG found this card but has no current price for it.');
    }

    const exact = options.filter(option => option.printing === values.printing
        && (graded || option.condition === values.condition));
    let pick = exact.length === 1 ? exact[0] : null;

    if (pick === null) {
        const wanted = graded ? values.printing : `${values.condition} ${values.printing}`;
        pick = await chooseOption(card,
            exact.length > 1
                ? 'JustTCG has more than one matching card. Select the correct one:'
                : `JustTCG has no ${wanted} listing for this card. Select the correct one:`,
            (exact.length > 1 ? exact : options).map(option => ({ label: tcgOptionLabel(option), value: option })));
        if (pick === null) {
            return null;
        }
    }

    // tcg_name keeps JustTCG's name when it differs, e.g. "Dustox (8 Delta)", so syncing finds the same card
    applyChoice(card, values, {
        set: pick.card.set,
        printing: pick.printing,
        ...(graded ? {} : { condition: pick.condition }),
        tcg_name: pick.card.name.toLowerCase() === values.name.toLowerCase() ? '' : pick.card.name,
    });

    if (graded) {
        return fetchTcgPrice(values);
    }
    return {
        price: pick.price,
        priceDate: result.price_date,
        fromApi: true,
        matched: `${pick.condition} ${pick.printing}`,
        company: null,
    };
}

// Database first, then JustTCG for incoming cards. A database price at least a day old is
// refreshed from JustTCG. Resolves to { source, cardId, warning }, or null when the employee went back.
async function resolveCard(card, values, outgoing, replaces) {
    const { available, count } = await findDatabaseCards(values, outgoing ? usedOutgoingIds(replaces) : null);

    if (available.length > 0) {
        const sets = [...new Set(available.map(row => row.set))];
        let row = available[0];

        if (sets.length > 1) {
            row = await chooseOption(card, 'This card is in the database in more than one set. Select the set:',
                sets.map(set => {
                    const setRow = available.find(candidate => candidate.set === set);
                    return { label: `${set} · ${usd.format(Number(setRow.price))} as of ${setRow.price_date}`, value: setRow };
                }));
            if (row === null) {
                return null;
            }
        }

        applyChoice(card, values, { set: row.set });
        let source = { price: Number(row.price), priceDate: row.price_date, fromApi: false };
        let warning = null;

        if (Date.now() - localMidnight(row.price_date) >= DAY_MS) {
            try {
                const fresh = await fetchTcgPrice(values);
                if (fresh.price !== null) {
                    source = fresh;
                }
            } catch (error) {
                warning = `${values.name}: showing the database price from ${row.price_date}. JustTCG: ${error.message}`;
            }
        }

        return { source, cardId: outgoing ? Number(row.card_id) : null, warning };
    }

    if (outgoing) {
        throw new Error(count > 0
            ? `Card not added. All ${count} matching card(s) in inventory are already in this trade.`
            : 'Card not added. Outgoing cards must be in inventory, and no matching card is in inventory.');
    }

    try {
        const source = await resolveFromTcg(card, values);
        return source === null ? null : { source, cardId: null, warning: null };
    } catch (error) {
        throw new Error(`Card not added. It is not in the database. ${error.message}`);
    }
}

function localMidnight(isoDate) {
    const [year, month, day] = isoDate.split('-').map(Number);
    return new Date(year, month - 1, day).getTime();
}

function setHidden(card, key, value) {
    card.querySelector(`input[name="cards[${card.dataset.index}][${key}]"]`).value = value;
}

function missingPriceText(state) {
    return `No ${state.source.company} Grade ${state.values.grade} price on JustTCG. Enter a price.`;
}

function sourceText(state) {
    const { source } = state;
    if (source.price === null) {
        return missingPriceText(state);
    }
    const label = source.fromApi ? `JustTCG${source.matched ? ', ' + source.matched : ''}` : 'database';
    return `as of ${source.priceDate} (${label})`;
}

// Database dates have no time, so they count from midnight. JustTCG and typed prices are from right now.
function setPriceDate(card, priceDate, pricedNow) {
    setHidden(card, 'price_date', priceDate);
    card.dataset.pricedAt = pricedNow ? Date.now() : localMidnight(priceDate);
}

function setOverridden(card, overridden) {
    setHidden(card, 'price_overridden', overridden ? '1' : '0');
    card.querySelector('.price-override').hidden = !overridden;
}

// Shows a price from the database or JustTCG and clears any override
function applySource(card, source) {
    const state = cardState.get(card);
    state.source = source;

    card.querySelector('.price-input').value = source.price === null ? '' : source.price.toFixed(2);
    setHidden(card, 'price_from_api', source.fromApi ? '1' : '0');
    setPriceDate(card, source.price === null ? today() : source.priceDate, source.fromApi);
    setOverridden(card, false);
    card.querySelector('.price-source').textContent = sourceText(state);

    refreshPage();
}

// Any edit that differs from the fetched price is an override, dated today
function onPriceInput(card) {
    const state = cardState.get(card);
    const { source } = state;
    const input = card.querySelector('.price-input');
    const blank = input.value.trim() === '';
    const typed = moneyValue(input);
    const matchesSource = source.price !== null && typed !== null && typed === Number(source.price.toFixed(2));

    if (matchesSource) {
        setPriceDate(card, source.priceDate, source.fromApi);
        card.querySelector('.price-source').textContent = sourceText(state);
    } else {
        setPriceDate(card, today(), true);
        card.querySelector('.price-source').textContent = source.price === null && blank
            ? missingPriceText(state)
            : `as of ${today()}`;
    }
    setOverridden(card, !matchesSource && !blank);
    refreshPage();
}

// Returns null on success or the error message. A graded card with no JustTCG price keeps its current price.
async function syncCardPrice(card) {
    const state = cardState.get(card);
    pendingPriceRequests++;
    card.querySelector('.sync-price').textContent = 'Syncing...';
    refreshPage();

    try {
        const source = await fetchTcgPrice(state.values);
        if (source.price === null) {
            return `No ${source.company} Grade ${state.values.grade} price on JustTCG. The current price was kept.`;
        }
        applySource(card, source);
        return null;
    } catch (error) {
        return error.message;
    } finally {
        pendingPriceRequests--;
        card.querySelector('.sync-price').textContent = 'Sync Price';
        refreshPage();
    }
}

function hiddenInput(name, value) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = value;
    return input;
}

function finishCard(card, values, source, cardId, photo = null) {
    const index = cardIndex++;
    card.dataset.index = index;
    cardState.set(card, { values, source, cardId, photo });

    const hiddenValues = {
        ...values,
        recieved: card.dataset.recieved,
        price_date: '',
        price_from_api: '0',
        price_overridden: '0',
    };
    const hidden = Object.entries(hiddenValues).map(([key, value]) => hiddenInput(`cards[${index}][${key}]`, value));

    const summary = document.createElement('p');
    summary.textContent = `${values.name} (${values.set} ${values.set_num})\n` +
        `${values.lang} · ${values.condition ?? 'Grade ' + values.grade} · ${values.printing}` +
        (photo ? ' · photo attached' : '');

    // Price row: editable price, where it came from, override note, sync button
    const priceRow = document.createElement('div');
    priceRow.className = 'card-price';

    const priceLabel = document.createElement('label');
    priceLabel.className = 'price-label';
    priceLabel.append('Price $');
    const priceInput = document.createElement('input');
    priceInput.type = 'text';
    priceInput.className = 'price-input';
    priceInput.name = `cards[${index}][price]`;
    priceInput.inputMode = 'decimal';
    priceInput.pattern = '\\d+(\\.\\d{1,2})?';
    priceInput.title = 'A dollar amount, e.g. 12.50';
    priceInput.required = true;
    priceInput.addEventListener('input', () => onPriceInput(card));
    priceLabel.append(priceInput);

    const priceSource = document.createElement('span');
    priceSource.className = 'price-source';

    const override = document.createElement('span');
    override.className = 'price-override';
    override.textContent = 'Price Overridden';
    override.hidden = true;

    const sync = document.createElement('button');
    sync.type = 'button';
    sync.className = 'sync-price';
    sync.textContent = 'Sync Price';
    sync.addEventListener('click', async () => {
        const error = await syncCardPrice(card);
        if (error !== null) {
            showStatus('gerror', `Could not sync ${values.name}: ${error}`);
        }
    });

    priceRow.append(priceLabel, priceSource, override, sync);

    const edit = document.createElement('button');
    edit.type = 'button';
    edit.textContent = 'Edit Card';
    edit.addEventListener('click', () => editCard(card));

    const remove = document.createElement('button');
    remove.type = 'button';
    remove.textContent = 'Remove';
    remove.addEventListener('click', () => {
        card.remove();
        refreshPage();
    });

    card.replaceChildren(summary, priceRow, ...hidden, edit, remove);
    card.classList.remove('editing');
    applySource(card, source);
}

// card_ids already claimed by the other outgoing cards on the page
function usedOutgoingIds(except) {
    return completedCards(document.querySelector('.trade-column[data-recieved="0"]'))
        .filter(card => card !== except)
        .map(card => cardState.get(card).cardId)
        .filter(id => id !== null);
}

function newCardForm(recieved) {
    const card = template.content.firstElementChild.cloneNode(true);
    card.dataset.recieved = recieved;
    return card;
}

// Reopens an added card's details in the Add Card form. The added card stays (hidden) until the
// edit is saved, so Cancel puts it back unchanged.
function editCard(card) {
    const { values } = cardState.get(card);
    const formCard = newCardForm(card.dataset.recieved);

    formCard.querySelectorAll('[data-field]').forEach(field => {
        if (values[field.dataset.field] !== undefined) {
            field.value = values[field.dataset.field];
        }
    });

    card.before(formCard);
    card.hidden = true;
    setupCard(formCard, card);
    updateCompleteButton();
}

// replaces = the added card being edited, or undefined for a new card
function setupCard(card, replaces) {
    const type = card.querySelector('[data-field="card_type"]');
    const toggleType = () => card.querySelectorAll('[data-type]').forEach(label => {
        const active = label.dataset.type === type.value;
        label.hidden = !active;
        label.querySelector('[data-field]').disabled = !active;
    });
    type.addEventListener('change', toggleType);
    toggleType();

    const setNum = card.querySelector('[data-field="set_num"]');
    const normalizeSetNum = () => { setNum.value = normalizeSetNumber(setNum.value); };
    setNum.addEventListener('change', normalizeSetNum);

    const cardError = card.querySelector('.card-error');
    const confirm = card.querySelector('.confirm-card');
    const confirmText = replaces ? 'Save Card' : 'Add Card';
    confirm.textContent = confirmText;

    // Cancel drops a new card, or puts back the card being edited unchanged
    card.querySelector('.cancel-card').addEventListener('click', () => {
        card.remove();
        if (replaces) {
            replaces.hidden = false;
        }
        refreshPage();
    });

    // Outgoing: the card must be in inventory. Incoming: look in the database first, then JustTCG.
    confirm.addEventListener('click', async () => {
        normalizeSetNum();
        const fields = [...card.querySelectorAll('[data-field]')].filter(field => !field.disabled);
        if (!fields.every(field => field.reportValidity())) {
            return;
        }

        const values = Object.fromEntries(fields.map(field => [field.dataset.field, field.value.trim()]));
        const outgoing = card.dataset.recieved === '0';
        cardError.hidden = true;
        card.inert = true;
        confirm.textContent = 'Checking...';

        try {
            const resolved = await resolveCard(card, values, outgoing, replaces);
            if (resolved !== null) {
                finishCard(card, values, resolved.source, resolved.cardId, photoFor(card, values, replaces));
                replaces?.remove();
                refreshPage();
                if (resolved.warning !== null) {
                    showStatus('gerror', resolved.warning);
                }
            }
        } catch (error) {
            cardError.textContent = error.message;
            cardError.hidden = false;
        } finally {
            card.inert = false;
            confirm.textContent = confirmText;
        }
    });
}

// Opens a new Add Card form at the bottom of a column and returns it
function openCardForm(column) {
    const card = newCardForm(column.dataset.recieved);
    column.querySelector('.card-list').appendChild(card);
    setupCard(card);
    updateCompleteButton();
    return card;
}

document.querySelectorAll('.add-card').forEach(button => {
    button.addEventListener('click', () => openCardForm(button.closest('.trade-column')));
});

// ---------- Scanner: fills in the name and set number on either side ----------
// One camera (scanner.php) serves both columns. Scan Card moves it under that column's buttons.
// A scan only fills the card form; the employee still picks language, condition, etc. and presses Add Card.

const scannerHolder = document.getElementById('scanner-holder');
let scanner = null;
let scanColumn = null;   // the column the camera is currently shown in

function updateScanLabels() {
    document.querySelectorAll('.scan-card').forEach(button => {
        const open = scanColumn !== null && button.closest('.trade-column') === scanColumn;
        button.querySelector('span').textContent = open ? 'Close Camera' : 'Scan Card';
    });
}

function closeScanner() {
    scanner?.stopCamera();
    scannerHolder.hidden = true;
    scanColumn = null;
    updateScanLabels();
}

// Puts a scan's name and set number into the column's open Add Card form, opening one if there isn't one.
// The set number goes through the same tidying as a typed one ("19" => "019").
function fillFromScan(column, { name, set_num, blob }) {
    const openForms = [...column.querySelectorAll('.trade-card.editing:not([inert])')];
    const card = openForms.length > 0 ? openForms[openForms.length - 1] : openCardForm(column);

    if (name) {
        card.querySelector('[data-field="name"]').value = name;
    }
    const setNumField = card.querySelector('[data-field="set_num"]');
    if (set_num) {
        setNumField.value = set_num;
        setNumField.dispatchEvent(new Event('change'));
    }

    // Keep the picture with this form. A retake on the same form replaces it.
    scanPhotos.set(card, {
        blob,
        name: card.querySelector('[data-field="name"]').value.trim(),
        setNum: setNumField.value.trim(),
    });
}

// The photo for a card being added, if it is still the card that was scanned. Editing an added
// card keeps its photo unless the name or set number changed.
function photoFor(card, values, replaces) {
    const sameText = (a, b) => a.trim().toLowerCase() === b.trim().toLowerCase();
    const scan = scanPhotos.get(card);

    if (scan && (sameText(values.name, scan.name) || sameText(values.set_num, scan.setNum))) {
        return scan.blob;
    }

    const old = replaces ? cardState.get(replaces) : undefined;
    if (old?.photo && old.values.name === values.name && old.values.set_num === values.set_num) {
        return old.photo;
    }
    return null;
}

// Cards from the database that match a search (name is a partial match, set_num an exact one)
async function searchCards(params) {
    const result = await readJson(await fetch(`${CARD_SEARCH_URL}?${new URLSearchParams(params)}`, { credentials: 'same-origin' }));
    if (result.success !== true) {
        throw new Error('could not look the card up');
    }
    return result.cards ?? [];
}

// After a trade is saved: gives each scanned photo to every card with that name and set number that has
// no picture yet (existing pictures are never replaced). Never throws, so a photo problem can't make a
// saved trade look like it failed. Resolves to { saved, problems }.
async function attachScanPhotos(jobs) {
    let saved = 0;
    const problems = [];

    for (const { values, cardId, photo } of jobs) {
        try {
            // The upload matches the stored name and set number exactly, so use the database's own values
            let reference = { name: values.name, set_num: values.set_num };
            if (cardId !== null) {
                const [row] = await searchCards({ card_id: String(cardId) });
                if (row === undefined) {
                    throw new Error('the saved card was not found');
                }
                reference = { name: row.name, set_num: row.set_num };
            }

            const same = (await searchCards(reference)).filter(row =>
                row.name.toLowerCase() === reference.name.toLowerCase() && row.set_num === reference.set_num);
            if (same.length === 0) {
                throw new Error('the saved card was not found');
            }
            if (same.every(row => row.image_url)) {
                continue;   // they all have a picture already
            }

            const body = new FormData();
            body.append('image', photo, 'scan.jpg');
            body.append('name', reference.name);
            body.append('set_num', reference.set_num);

            const result = await readJson(await fetch(IMAGE_UPDATE_URL, { method: 'POST', body, credentials: 'same-origin' }));
            if (result.success !== true) {
                throw new Error(result.message ?? 'the upload failed');
            }
            if (result.updated !== false) {
                saved++;
            }
        } catch (error) {
            problems.push(`${values.name}: ${error.message}`);
        }
    }

    return { saved, problems };
}

document.querySelectorAll('.scan-card').forEach(button => {
    button.addEventListener('click', () => {
        const column = button.closest('.trade-column');

        if (scanner === null) {
            return showStatus('gerror', 'The scanner is not available. Reload the page and try again.');
        }

        // Pressing it again closes the camera
        if (scanColumn === column) {
            return closeScanner();
        }

        closeScanner();   // if it was open on the other side
        scanColumn = column;
        column.querySelector('.scan-slot').appendChild(scannerHolder);
        scannerHolder.hidden = false;
        updateScanLabels();
        scanner.startCamera();   // starts right away; the browser asks for permission once
    });
});

// scanner.js is loaded with `defer`, so it is ready by DOMContentLoaded
document.addEventListener('DOMContentLoaded', () => {
    if (typeof initScanner !== 'function') {
        return;
    }

    scanner = initScanner({
        onCard: ({ name, set_num, blob }) => {
            if (scanColumn === null) {
                return;
            }
            fillFromScan(scanColumn, { name, set_num, blob });
            return `Filled in ${[name, set_num].filter(Boolean).join(' · ')}. Check it in the card form, or press Retake to scan again.`;
        }
    });
});

// Syncs every card priced over 24 hours ago, one request at a time
updatePricesButton.addEventListener('click', async () => {
    const staleCards = completedCards().filter(isPriceStale);
    const errors = [];

    showStatus('', `Updating ${staleCards.length} price(s)...`);
    for (const card of staleCards) {
        const error = await syncCardPrice(card);
        if (error !== null) {
            errors.push(`${cardState.get(card).values.name}: ${error}`);
        }
    }

    const updated = staleCards.length - errors.length;
    if (errors.length > 0) {
        showStatus('gerror', [`Updated ${updated} of ${staleCards.length} price(s). Could not update:`, ...errors].join('\n'));
    } else {
        showStatus('gmessage', `Updated ${updated} price(s).`);
    }
});

moneyInputs.forEach(input => input.addEventListener('input', () => {
    updateMoney();
    updateTotals();
}));
cardsOnly.addEventListener('change', () => {
    updateMoney();
    updateTotals();
});

// Handle submission, check data in input fields, clear form after successful submission.
// The browser blocks submitting while a price field is blank or not a dollar amount.
form.addEventListener('submit', async event => {
    event.preventDefault();

    if (form.querySelector('.trade-card.editing') || pendingPriceRequests > 0) {
        return;
    }
    if (!form.querySelector('.trade-card')) {
        return showStatus('gerror', 'Add at least one card.');
    }
    if (!cardsOnly.checked && moneyInputs.every(input => input.value.trim() !== '')) {
        return showStatus('gerror', 'Only one money field can be filled.');
    }

    completeButton.disabled = true;
    showStatus('', 'Saving transaction...');

    try {
        const response = await fetch(form.action, { method: 'POST', body: new FormData(form) });
        const result = await response.json().catch(() => ({}));

        if (result.success !== true) {
            throw new Error([result.message ?? 'Unable to complete the transaction.', ...(result.errors ?? [])].join('\n'));
        }

        // Keep the scanned photos before the cards are cleared away
        const photoJobs = completedCards().map(card => cardState.get(card)).filter(state => state?.photo);

        form.querySelectorAll('.trade-card').forEach(card => card.remove());
        form.reset();
        updateMoney();
        closeScanner();
        showStatus('gmessage', result.message);

        if (photoJobs.length > 0) {
            showStatus('gmessage', `${result.message}\nSaving photos...`);
            const { saved, problems } = await attachScanPhotos(photoJobs);

            if (problems.length > 0) {
                showStatus('gerror', [result.message, 'These photos were not saved:', ...problems].join('\n'));
            } else if (saved > 0) {
                showStatus('gmessage', `${result.message}\nPhotos saved for ${saved} card(s).`);
            } else {
                showStatus('gmessage', result.message);
            }
        }
    } catch (error) {
        showStatus('gerror', error.message);
    } finally {
        refreshPage();
    }
});

// A price pulled while the page is open can pass 24 hours old, so recheck every minute
setInterval(refreshPriceControls, 60 * 1000);

updateMoney();
refreshPage();