<?php

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . "/includes/auth_cookie.php";
requirePageRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

include "includes/header.php";
include "navigation.php";

function postString($key, $default = '')
{
    return isset($_POST[$key]) && is_string($_POST[$key])
        ? trim($_POST[$key])
        : $default;
}

function escape($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

$set_input = postString('text1');
$set_number_input = postString('text2');
$name_input = postString('text3');
$language_input = postString('extra1', 'en');
$condition_input = postString('extra2', 'Near Mint');
$card_type_input = postString('card_type', 'raw');
$printing_input = postString('printing');

if (!in_array($card_type_input, ['raw', 'graded'], true)) {
    $card_type_input = 'raw';
}

$languages = [
    'en' => 'English',
    'jap' => 'Japanese',
    'ch' => 'Chinese',
    'kor' => 'Korean',
];

if (!isset($languages[$language_input])) {
    $language_input = 'en';
}

$rawConditions = [
    'Near Mint',
    'Lightly Played',
    'Moderately Played',
    'Heavily Played',
    'Damaged',
    'Sealed',
];

$legacyConditions = [
    'mint' => 'Near Mint',
    'near-mint' => 'Near Mint',
];

$condition_input = $legacyConditions[$condition_input]
    ?? $condition_input;

if (!in_array($condition_input, $rawConditions, true)) {
    $condition_input = 'Near Mint';
}

$printingOptions = [
    'Normal',
    'Holofoil',
    '1st Edition Holofoil',
    'Unlimited Holofoil',
];

if (
    $printing_input !== ''
    && !in_array($printing_input, $printingOptions, true)
) {
    $printingOptions[] = $printing_input;
}

$setsFile = __DIR__ . '/api/just_tcg/sets.txt';

$sets = [];
$setsError = '';

if (!is_file($setsFile) || !is_readable($setsFile)) {
    $setsError =
        'No readable sets.txt found. Click Update Sets to create it.';
} else {
    $contents = file_get_contents($setsFile);

    if ($contents === false) {
        $setsError = 'Could not read sets.txt.';
    } else {
        $decoded = json_decode($contents, true);

        if (
            json_last_error() !== JSON_ERROR_NONE
            || !is_array($decoded)
        ) {
            $setsError = 'sets.txt does not contain valid JSON.';
        } else {
            $savedSets = $decoded['data'] ?? $decoded;

            if (!is_array($savedSets)) {
                $setsError = 'No sets list found in sets.txt.';
            } else {
                foreach ($savedSets as $set) {
                    if (
                        !is_array($set)
                        || !isset($set['id'], $set['name'])
                        || !is_string($set['id'])
                        || !is_string($set['name'])
                    ) {
                        continue;
                    }

                    $sets[] = $set;
                }

                if (!$sets) {
                    $setsError =
                        'The saved file contains no usable sets.';
                }
            }
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Just TCG Card List</title>

    <style>
        .just-tcg-container {
            max-width: 1300px;
            width: 100%;
            margin: 40px auto;
            padding: 0 20px;
            box-sizing: border-box;
        }

        #card-form,
        .sets-section {
            max-width: 750px;
        }

        .field {
            margin-bottom: 16px;
        }

        .just-tcg-container label {
            display: block;
            margin-bottom: 6px;
        }

        .just-tcg-container input,
        .just-tcg-container select {
            box-sizing: border-box;
            width: 100%;
            padding: 8px;
        }

        .just-tcg-container button {
            padding: 8px 14px;
            cursor: pointer;
        }

        .just-tcg-container button:disabled {
            cursor: not-allowed;
            opacity: 0.6;
        }

        .just-tcg-container details {
            margin-bottom: 20px;
        }

        .just-tcg-container summary {
            cursor: pointer;
            margin-bottom: 16px;
        }

        .just-tcg-container section {
            margin-bottom: 28px;
        }

        .error {
            color: #b00020;
        }

        .success {
            color: #176b28;
        }

        .help-text {
            display: block;
            margin-top: 6px;
            color: #555;
            font-size: 0.9rem;
            line-height: 1.4;
        }

        .table-container {
            overflow-x: auto;
            margin-top: 16px;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .data-table th,
        .data-table td {
            padding: 10px;
            border-bottom: 1px solid #ddd;
            vertical-align: top;
        }

        .data-table th {
            background: #f5f5f5;
        }

        .market-price {
            white-space: nowrap;
            font-weight: 600;
        }

        .just-tcg-container .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 16px;
        }

        .result-group {
            margin-bottom: 28px;
        }

        .result-group h3 {
            margin-bottom: 8px;
        }

        .result-description {
            color: #555;
            font-size: 0.9rem;
        }

        [hidden] {
            display: none !important;
        }
    </style>
</head>

<body>
    <div class="just-tcg-container">
        <h1>Manually Add Cards</h1>

        <section class="sets-section">
            <button id="update-sets-button" type="button">
                Update Sets
            </button>

            <p id="update-sets-status" role="status" aria-live="polite"></p>

            <p>
                <span id="sets-count"><?= count($sets) ?></span>
                sets loaded.
            </p>

            <p id="sets-file-error" class="error" <?= $setsError === '' ? 'hidden' : '' ?>><?= escape($setsError) ?></p>
        </section>

        <section id="scan-section">
            <h2>Scan a Card</h2>

            <p class="help-text">
                Take a picture of the card and its name and set number are
                filled in below. If it didn't read it right, press Retake, or
                correct the fields by hand. Choosing a set is optional and
                only narrows the search. The photo is saved with the card when
                you press Add to Database.
            </p>

            <?php include __DIR__ . "/scanner.php"; ?>
        </section>

        <form id="card-form" method="post">
            <h2>Add a Card</h2>

            <div class="field">
                <label for="text1">Set (optional)</label>

                <select id="text1" name="text1">
                    <option value="">-- Any set --</option>

                    <?php foreach ($sets as $set): ?>
                        <option value="<?= escape($set['id']) ?>" <?= $set_input === $set['id']
                              ? 'selected'
                              : '' ?>>
                            <?= escape($set['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="text2">Set Number (required)</label>

                <input type="text" id="text2" name="text2" required value="<?= escape($set_number_input) ?>"
                    placeholder="For example: 4 or 004/102">
            </div>

            <div class="field">
                <label for="text3">Name (required)</label>

                <input type="text" id="text3" name="text3" required value="<?= escape($name_input) ?>"
                    placeholder="For example: Charizard">
            </div>

            <details open>
                <summary>More options</summary>

                <div class="field">
                    <label for="extra1">Language</label>

                    <select id="extra1" name="extra1">
                        <?php foreach ($languages as $value => $label): ?>
                            <option value="<?= escape($value) ?>" <?= $language_input === $value
                                  ? 'selected'
                                  : '' ?>>
                                <?= escape($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="card_type">Card Type</label>

                    <select id="card_type" name="card_type" required>
                        <option value="raw" <?= $card_type_input === 'raw'
                            ? 'selected'
                            : '' ?>>
                            Raw
                        </option>

                        <option value="graded" <?= $card_type_input === 'graded'
                            ? 'selected'
                            : '' ?>>
                            Graded
                        </option>
                    </select>
                </div>

                <div class="field" id="raw-condition-field" <?= $card_type_input === 'graded' ? 'hidden' : '' ?>>
                    <label for="extra2">Condition</label>

                    <select id="extra2" name="extra2" <?= $card_type_input === 'raw'
                        ? 'required'
                        : 'disabled' ?>>
                        <?php foreach ($rawConditions as $condition): ?>
                            <option value="<?= escape($condition) ?>" <?= $condition_input === $condition
                                  ? 'selected'
                                  : '' ?>>
                                <?= escape($condition) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field" id="graded-condition-field" <?= $card_type_input === 'raw' ? 'hidden' : '' ?>>
                    <label for="graded_variant_id">Grading Option</label>

                    <select id="graded_variant_id" name="graded_variant_id" aria-describedby="graded-help"
                        <?= $card_type_input === 'raw' ? 'disabled' : '' ?>>
                        <option value="">
                            -- All available grades --
                        </option>
                    </select>

                    <small id="graded-help" class="help-text">
                        Grade choices load only after you query the list.
                        Select a returned grade and add a new entry to
                        queue that specific variant.
                    </small>
                </div>

                <div class="field">
                    <label for="printing">Printing</label>

                    <select id="printing" name="printing">
                        <option value="">-- Any printing --</option>

                        <?php foreach ($printingOptions as $printing): ?>
                            <option value="<?= escape($printing) ?>" <?= $printing_input === $printing
                                  ? 'selected'
                                  : '' ?>>
                                <?= escape($printing) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <small class="help-text">
                        Use Any printing for the broadest search.
                    </small>
                </div>
            </details>

            <button id="add-card-button" type="submit">
                Add to List
            </button>

            <p class="help-text">
                Adding a card does not call JustTCG.
                Queries run only when you press Query Listed Cards.
            </p>

            <p id="add-card-status" role="status" aria-live="polite"></p>
        </form>

        <noscript>
            <p class="error">
                Enable JavaScript to queue and query cards.
            </p>
        </noscript>

        <section>
            <h2>
                Queued Cards
                (<span id="queue-count">0</span>/20)
            </h2>

            <p id="empty-queue-message">No cards added yet.</p>

            <div class="table-container">
                <table id="queue-table" class="data-table" hidden>
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Card</th>
                            <th scope="col">Set</th>
                            <th scope="col">Number</th>
                            <th scope="col">Type</th>
                            <th scope="col">Condition / Grade</th>
                            <th scope="col">Printing</th>
                            <th scope="col">Language</th>
                            <th scope="col">Status</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>

                    <tbody id="queue-body"></tbody>
                </table>
            </div>

            <div class="actions">
                <button id="query-list-button" type="button" disabled>
                    Query Listed Cards
                </button>

                <button id="clear-list-button" type="button" disabled>
                    Clear List
                </button>
            </div>

            <p class="help-text">
                Entries store a snapshot of your selections.
                Changing the form does not change entries already queued.
                Refreshing this page clears the list.
            </p>
        </section>

        <section>
            <h2>Card Results</h2>

            <p id="card-request-status" role="status" aria-live="polite"></p>

            <div id="card-results"></div>
        </section>

        <script>
            const mainURL = <?= json_encode($mainURL, JSON_HEX_TAG) ?>;
        </script>

        <script src="script.js"></script>

        <script src="tcg.js" defer></script>

</body>

</html>

<?php
include "includes/footer.php";
?>