<?php 

require_once __DIR__ . "/includes/config.php";
require_once __DIR__ . "/includes/PokeDatabase.php";
require_once __DIR__ . "/includes/trade_options.php";

include "includes/header.php";
include "navigation.php";
include "includes/functions.php";

$isManager = $isLoggedIn && strtolower(trim($sessionUser["role"])) === ROLE_MANAGER;

$cardId = $_GET["card_id"] ?? null;

// Show each message once
    $flash = takeFlash();
    $error = $flash["error"];
    $message = $flash["message"];

    // Fetch transactions
    $sessionToken = $_COOKIE[SESSION_COOKIE] ?? "";

    $requestHeaders = "Accept: application/json\r\n";

    if (is_string($sessionToken) && preg_match('/^[0-9a-f]{64}$/', $sessionToken)) {
        $requestHeaders .= "Cookie: " . SESSION_COOKIE . "=" . $sessionToken . "\r\n";
    }

    $url = rtrim($mainURL, "/") . "/api/cards/search?card_id={$cardId}";

    $options = [
        "http" => [
            "method"        => "GET",
            "header"        => $requestHeaders,
            "timeout"       => 8,
            "ignore_errors" => true
        ],
        "ssl" => [
            "verify_peer"       => false,
            "verify_peer_name"  => false,
            "allow_self_signed" => true
        ]
    ];

    $response = @file_get_contents($url, false, stream_context_create($options));
    $result = json_decode((string)$response, true);

    $httpCode = 0;
    if (isset($http_response_header[0]) &&
        preg_match('#HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m)) {
        $httpCode = (int) $m[1];
    }

    // Not logged in, send them to log in
    if ($httpCode === 401) {
        setFlash("error", $result["message"] ?? "You must be logged in to do that.");
        header("Location: login.php?page=login");
        exit;
    }

    $cards = null;
    if (is_array($result) && ($result["success"] ?? false) === true) {
        $cards = $result["cards"];
    } elseif ($error === "") {
        $error = $result["message"] ?? "Unable to load card data.";
    }

// Display the card's data
$card = $cards[0] ?? null;

if ($card === null) {
    echo "<p>" . htmlspecialchars((string)($error ?: "Card not found.")) . "</p>";
    exit;
}

    $cardId = $card["card_id"];
    $cardName = $card["name"];
    $cardSet = $card["set"];
    $cardSetNum = $card["set_num"];
    $language = $card["lang"];
    $price = $card["price"];
    $priceDate = $card["price_date"];
    $condition = $card["condition"];
    $print = $card["printing"];
    $grade = $card["grade"] ?? "";
    $imageUrl = $card["image_url"] ?? "";

// ------------------------------------------------------------
// Stock count, from the REST API: GET api/cards/stock/{card_id}
// (copies on record minus copies sold; the work is done in the API, not here)
// ------------------------------------------------------------
$inStock = null;          // null = the count could not be loaded
$totalCount = 0;
$soldCount = 0;

$stockUrl = rtrim($mainURL, "/") . "/api/cards/stock/" . urlencode((string)$cardId);
$stockResponse = @file_get_contents($stockUrl, false, stream_context_create($options));
$stockResult = json_decode((string)$stockResponse, true);

if (is_array($stockResult) && ($stockResult["success"] ?? false) === true) {
    $totalCount    = (int)($stockResult["total"] ?? 0);
    $soldCount     = (int)($stockResult["sold"] ?? 0);
    $inStock       = (int)($stockResult["in_stock"] ?? 0);
} else {
    error_log("Stock count failed: " . ($stockResult["message"] ?? "no response from " . $stockUrl));
}

// ------------------------------------------------------------
// Dropdown options
// ------------------------------------------------------------

// Merges lists case-insensitively. Returns [options (value => label), the saved value as spelled in the list].
function cp_build_options(array $base, array $extra, string $current): array
{
    $options = [];
    $seen = [];

    foreach (array_merge($base, $extra, [$current]) as $value) {
        $value = trim((string)$value);
        if ($value === '') {
            continue;
        }

        $key = strtolower($value);
        if (!isset($seen[$key])) {
            $seen[$key] = $value;
            $options[$value] = $value;
        }
    }

    return [$options, $seen[strtolower(trim($current))] ?? ''];
}

function cp_options_html(array $options, string $selected): string
{
    $html = '';

    foreach ($options as $value => $label) {
        $value = (string)$value;
        $html .= '<option value="' . htmlspecialchars($value, ENT_QUOTES) . '"'
            . ($value === $selected ? ' selected' : '') . '>'
            . htmlspecialchars((string)$label, ENT_QUOTES) . '</option>';
    }

    return $html;
}

// The lists come from includes/trade_options.php, so this page offers the same choices as the Trades page.
[$setOptions, $setSelected] = cp_build_options([], getSetNames(), (string)$cardSet);

[$printOptions, $printSelected] = cp_build_options(TRADE_PRINTINGS, [], (string)$print);
$printOptions = ['' => 'None'] + $printOptions;

[$conditionOptions, $conditionSelected] = cp_build_options(TRADE_CONDITIONS, [], (string)$condition);
$conditionOptions = ['' => 'None (graded card)'] + $conditionOptions;

[$languageOptions, $languageSelected] = cp_build_options(TRADE_LANGUAGES, [], (string)$language);

// PSA 1 to 10, or no grade. 
$gradeText = trim((string)$grade);
$gradeNumber = null;
$gradePrefix = '';

if ($gradeText !== ''
    && preg_match('/^(PSA\s*)?(\d{1,2})$/i', $gradeText, $gradeMatch)
    && (int)$gradeMatch[2] >= 1 && (int)$gradeMatch[2] <= 10) {
    $gradeNumber = (int)$gradeMatch[2];
    $gradePrefix = ($gradeMatch[1] ?? '') !== '' ? 'PSA ' : '';
}

$gradeOptions = ['' => 'Not graded'];
for ($i = 1; $i <= 10; $i++) {
    $gradeOptions[$gradePrefix . $i] = "PSA $i";
}

$gradeSelected = '';
if ($gradeNumber !== null) {
    $gradeSelected = $gradePrefix . $gradeNumber;
} elseif ($gradeText !== '') {
    $gradeOptions[$gradeText] = $gradeText;
    $gradeSelected = $gradeText;
}

$h = function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES);
};

?>

<div id="main">
  <form id="cardForm" autocomplete="off" action="api/cards/update/<?= $h($cardId) ?>"
        data-saved-name="<?= $h($cardName) ?>"
        data-saved-set-num="<?= $h($cardSetNum) ?>"
        data-main-url="<?= $h($mainURL) ?>">
    <!-- Hidden so PHP script knows which database row to update -->
    <input type="hidden" name="card_id" value="<?= $h($cardId) ?>">

    <div class="field-row heading-h1">
        <input type="text" name="name" value="<?= $h($cardName) ?>" aria-label="Card name" readonly>
    </div>

    <div class="field-row heading-h2">
        <span>Price (Updated on <span id="priceDate"><?= $h($priceDate) ?></span>): $</span>
        <input type="number" inputmode="decimal" step="0.01" min="0" name="price" class="heading-h2 inline-input" value="<?= $h($price) ?>" readonly>
        <button type="button" id="updatePrice" class="invisible">Update Price</button>
    </div>

    <!-- Display only (a span, not an input), so the edit/save code ignores it -->
    <div class="field-row heading-h2">
        <span id="stockCount">In stock: <?= $inStock === null ? "unavailable" : (int)$inStock ?></span>
        <?php if ($inStock !== null): ?>
            <small class="help-text">(<?= (int)$totalCount ?> on record, <?= (int)$soldCount ?> sold)</small>
        <?php endif; ?>
    </div>

    <div class="card-fields">
        <div class="card-field">
            <label for="cardSet">Card Set</label>
            <select id="cardSet" name="set" disabled><?= cp_options_html($setOptions, $setSelected) ?></select>
        </div>

        <div class="card-field">
            <label for="cardSetNum">Card Set Number</label>
            <input type="text" id="cardSetNum" name="set_num" value="<?= $h($cardSetNum) ?>" readonly>
        </div>

        <div class="card-field">
            <label for="print">Print Edition</label>
            <select id="print" name="printing" disabled><?= cp_options_html($printOptions, $printSelected) ?></select>
        </div>

        <div class="card-field">
            <label for="condition">Card Condition</label>
            <select id="condition" name="condition" disabled><?= cp_options_html($conditionOptions, $conditionSelected) ?></select>
        </div>

        <div class="card-field">
            <label for="grade">PSA Grade</label>
            <select id="grade" name="grade" disabled><?= cp_options_html($gradeOptions, $gradeSelected) ?></select>
        </div>

        <div class="card-field">
            <label for="language">Card Language</label>
            <select id="language" name="language" disabled><?= cp_options_html($languageOptions, $languageSelected) ?></select>
        </div>
    </div>

    <div class="field-row image-row">
        <img id="cardImage" alt="Card image"
        <?php if ($imageUrl): ?>src="<?= $h(str_replace('\\', '/', (string)($mainURL . $imageUrl))) ?>"<?php else: ?>hidden<?php endif; ?>>
        <p id="noImage" <?= $imageUrl ? 'hidden' : '' ?>>No image yet</p>

        <!-- Camera for Edit Image. While it is open it takes the picture's place. -->
        <div id="imagePanel" hidden>
            <?php include __DIR__ . "/scanner.php"; ?>
        </div>

        <div class="button-row">
            <button type="button" id="editImage" class="invisible">Edit Image</button>
            <?php if ($isManager): ?>
                <button type="button" id="editBtn">Edit</button>
            <?php endif; ?>
            <button type="submit" id="submitBtn" class="invisible">Submit</button>
        </div>

        <p id="formStatus" role="status"></p>
    </div>
  </form>
</div>
<script src="cardUpdate.js?v=<?= (int)@filemtime(__DIR__ . "/cardUpdate.js") ?>"></script>