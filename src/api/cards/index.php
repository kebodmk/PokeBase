<?php

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

require_once __DIR__ . "/../../includes/config.php";
require_once __DIR__ . "/../../includes/PokeDatabase.php";
require_once __DIR__ . "/../../includes/json_functions.php";
require_once __DIR__ . '/../api_functions.php';
require_once __DIR__ . '/card_functions.php';

// Pads both numbers of a set number to 3 digits: 0/39 -> 000/039.
// Anything that isn't number/number (such as TG05/TG30) is left as it is.
function formatSetNum(string $value): string
{
    $value = trim($value);
    if (!preg_match('~^(\d+)\s*/\s*(\d+)$~', $value, $m)) {
        return $value;
    }
    return str_pad($m[1], 3, '0', STR_PAD_LEFT) . '/' . str_pad($m[2], 3, '0', STR_PAD_LEFT);
}

$method = $_SERVER['REQUEST_METHOD'];

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

$parts = explode('/', trim($path, '/'));
$cardsIndex = array_search('cards', $parts, true);
$routePart = $cardsIndex !== false ? ($parts[$cardsIndex + 1] ?? null) : null;
$subResource = $cardsIndex !== false ? ($parts[$cardsIndex + 2] ?? null) : null;

/*
------------------------------------------------------------
GET /api/cards/search?card_id=&name=&set=&set_num=&set_num_contains=&lang=&condition=&printing=&grade=&price_date=&price_min=&price_max=&in_inventory=&dedupe=&page=&per_page=
GET /api/cards/search?options=1&in_inventory=1   (distinct sets and printings for the filter dropdowns)
------------------------------------------------------------
*/

if ($routePart === 'search') {
    if ($method !== 'GET') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    // In inventory = the card was received (an exchanged_cards row with recieved <> 0)
    // and has not gone out (no exchanged_cards row with recieved = 0)
    $inventorySql = function (string $alias): string {
        return "EXISTS (SELECT 1 FROM exchanged_cards e WHERE e.card_id = $alias.card_id AND e.recieved <> 0)
                AND NOT EXISTS (SELECT 1 FROM exchanged_cards e WHERE e.card_id = $alias.card_id AND e.recieved = 0)";
    };
    $inInventory = ($_GET['in_inventory'] ?? '') === '1';

    // Distinct values for the Set / Print dropdowns (they can't be built from one page of cards)
    if (($_GET['options'] ?? '') === '1') {
        $where = $inInventory ? ' WHERE ' . $inventorySql('cards') : '';
        $sets = PokeDatabase::getDataFromSQL("SELECT DISTINCT `set` FROM cards$where ORDER BY `set`", []);
        $printings = PokeDatabase::getDataFromSQL("SELECT DISTINCT printing FROM cards$where ORDER BY printing", []);

        sendJson(200, [
            'success'   => true,
            'sets'      => array_values(array_filter(array_column($sets, 'set'), 'strlen')),
            'printings' => array_values(array_filter(array_column($printings, 'printing'), 'strlen')),
        ]);
    }

    // name is a partial match, the other text columns are exact matches
    $exactColumns = ['card_id', 'set', 'set_num', 'lang', 'condition', 'printing', 'grade'];
    $conditions = [];
    $search_params = [];

    $name = trim((string)($_GET['name'] ?? ''));
    if ($name !== '') {
        $conditions[] = '`name` LIKE :name';
        $search_params[':name'] = '%' . addcslashes($name, '%_\\') . '%';
    }

    // Partial set number match (the inventory search box); set_num itself stays an exact match
    $setNumContains = trim((string)($_GET['set_num_contains'] ?? ''));
    if ($setNumContains !== '') {
        $patterns = [$setNumContains];

        // Once there is a slash, the first number is complete, so pad it. The second may
        // still be half typed, so allow zeros in front of it: 9/3 finds 009/039.
        if (preg_match('~^(\d+)\s*/\s*(\d*)$~', $setNumContains, $m)) {
            $left = str_pad($m[1], 3, '0', STR_PAD_LEFT) . '/';
            $patterns = [$left . $m[2]];
            for ($width = strlen($m[2]) + 1; $m[2] !== '' && $width <= 3; $width++) {
                $patterns[] = $left . str_pad($m[2], $width, '0', STR_PAD_LEFT);
            }
        }

        $likes = [];
        foreach ($patterns as $i => $pattern) {
            $likes[] = "`set_num` LIKE :set_num_like$i";
            $search_params[":set_num_like$i"] = '%' . addcslashes($pattern, '%_\\') . '%';
        }
        $conditions[] = '(' . implode(' OR ', $likes) . ')';
    }

    foreach ($exactColumns as $column) {
        $value = trim((string)($_GET[$column] ?? ''));
        if ($column === 'set_num') {
            $value = formatSetNum($value);
        }
        if ($value !== '') {
            $conditions[] = "`$column` = :$column";
            $search_params[':' . $column] = $value;
        }
    }

    $priceDate = trim((string)($_GET['price_date'] ?? ''));
    if ($priceDate !== '') {
        if (!isValidDate($priceDate)) {
            sendJson(400, ['success' => false, 'message' => 'price_date must be a date formatted YYYY-MM-DD.']);
        }
        $conditions[] = 'price_date = :price_date';
        $search_params[':price_date'] = $priceDate;
    }

    // price is a FLOAT column, so it is searched by range instead of exact equality
    foreach (['price_min' => '>=', 'price_max' => '<='] as $param => $operator) {
        $value = trim((string)($_GET[$param] ?? ''));
        if ($value !== '') {
            if (!is_numeric($value)) {
                sendJson(400, ['success' => false, 'message' => "$param must be a number."]);
            }
            $conditions[] = "price $operator :$param";
            $search_params[':' . $param] = (float)$value;
        }
    }

    if ($inInventory) {
        $conditions[] = $inventorySql('cards');

        // One row per name/set number/set/printing/condition, keeping the lowest card_id
        // that is in inventory (this is done here so page counts are correct)
        if (($_GET['dedupe'] ?? '') === '1') {
            $conditions[] = 'NOT EXISTS (
                SELECT 1 FROM cards d
                WHERE d.`name` = cards.`name`
                  AND d.set_num <=> cards.set_num
                  AND d.`set` <=> cards.`set`
                  AND d.printing <=> cards.printing
                  AND d.`condition` <=> cards.`condition`
                  AND d.card_id < cards.card_id
                  AND ' . $inventorySql('d') . '
            )';
        }
    }

    $whereSql = count($conditions) > 0 ? ' WHERE ' . implode(' AND ', $conditions) : '';

    // Pagination: 20 per page by default, capped at 100
    $perPage = (int)($_GET['per_page'] ?? 20);
    $perPage = max(1, min(100, $perPage));
    $page = max(1, (int)($_GET['page'] ?? 1));

    $countRows = PokeDatabase::getDataFromSQL('SELECT COUNT(*) AS total FROM cards' . $whereSql, $search_params);
    $total = (int)($countRows[0]['total'] ?? 0);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);          // asking for a page past the end gives the last page
    $offset = ($page - 1) * $perPage;

    // LIMIT/OFFSET are cast to ints above, so they are safe to put in the SQL directly
    $search_sql = 'SELECT ' . CARD_SELECT_COLUMNS . ' FROM cards' . $whereSql
                . ' ORDER BY `name`, card_id'
                . " LIMIT $perPage OFFSET $offset";

    $cards = PokeDatabase::getDataFromSQL($search_sql, $search_params);

    sendJson(200, [
        'success'     => true,
        'count'       => count($cards),   // cards on this page
        'total'       => $total,          // cards matching across all pages
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
        'cards'       => $cards,
    ]);
}

/*
------------------------------------------------------------
GET /api/cards/stock/{card_id}
------------------------------------------------------------
Copies of a card in stock = copies on record minus copies sold.

- Copies on record: every cards row that is the same card (same name, set, set number,
  language, printing, condition and grade). Cards added by hand, with no transaction,
  count too, because they are counted from the cards table and not from exchanged_cards.
- Copies sold: exchanged_cards rows for those cards with recieved = 0 (the card went out).

LEFT JOIN keeps cards that have no transaction at all. A card with several exchange rows
shows up several times in the join, so copies are counted with COUNT(DISTINCT card_id).
<=> is MySQL's NULL-safe equals, so a card with no printing or grade still matches.
*/
if ($routePart === 'stock') {
    if ($method !== 'GET') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    // Cast to int so the id is safe to place in the query
    $cardId = (int) requireRouteId($subResource);

    if (getCardById($cardId) === null) {
        sendJson(404, ['success' => false, 'message' => 'Card not found.']);
    }

    $rows = PokeDatabase::getDataFromSQL("
        SELECT
            COUNT(DISTINCT c.card_id) AS total_count,
            COUNT(CASE WHEN ec.recieved = 0 THEN 1 END) AS sold_count
        FROM cards target
        JOIN cards c
            ON  c.name = target.name
            AND c.`set` = target.`set`
            AND c.set_num = target.set_num
            AND c.lang = target.lang
            AND c.printing <=> target.printing
            AND c.`condition` <=> target.`condition`
            AND c.grade <=> target.grade
        LEFT JOIN exchanged_cards ec ON ec.card_id = c.card_id
        WHERE target.card_id = {$cardId}
    ");

    $total = (int)($rows[0]['total_count'] ?? 0);
    $sold  = (int)($rows[0]['sold_count'] ?? 0);

    sendJson(200, [
        'success'  => true,
        'card_id'  => $cardId,
        'total'    => $total,
        'sold'     => $sold,
        'in_stock' => max(0, $total - $sold),
    ]);
}

/*
------------------------------------------------------------
POST /api/cards/add
------------------------------------------------------------
*/
if ($routePart === 'add') {
    if ($method !== 'POST') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    $data = getJsonBody();
    [$fields, $errors] = validateCardFields($data, false);

    if (count($errors) > 0) {
        sendValidationErrors($errors);
    }

    if (isset($fields['set_num'])) {
        $fields['set_num'] = formatSetNum((string)$fields['set_num']);
    }

    $cardId = insertCard($fields);
    
    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date' => date('Y-m-d'),
        ':notes' => "{$fields['name']} card added.",
    ]);
    sendJson(201, [
        'success' => true,
        'message' => 'Card added.',
        'card' => getCardById($cardId),
    ]);
}

/*
------------------------------------------------------------
PUT /api/cards/update/{card_id}
------------------------------------------------------------
*/
if ($routePart === 'update') {
    if ($method !== 'PUT') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    $cardId = requireRouteId($subResource);

    if (getCardById($cardId) === null) {
        sendJson(404, ['success' => false, 'message' => 'Card not found.']);
    }

    $data = getJsonBody();
    [$fields, $errors] = validateCardFields($data, true);

    if (count($errors) > 0) {
        sendValidationErrors($errors);
    }

    if (count($fields) === 0) {
        sendJson(400, ['success' => false, 'message' => 'No card fields were provided to update.']);
    }

    if (isset($fields['set_num'])) {
        $fields['set_num'] = formatSetNum((string)$fields['set_num']);
    }

    [$update_sql, $update_params] = buildUpdateQuery('cards', 'card_id', $cardId, $fields);
    PokeDatabase::executeSQL($update_sql, $update_params);

    // Re-read so we use the card's current name and set number
    $updatedCard = getCardById($cardId);

    // Activates only when an image URL was part of this update
    $imageSynced = false;
    if (!empty($fields['image_url'])) {
        syncImageToMatchingCards($updatedCard, $fields['image_url']);
        $imageSynced = true;
    }

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    $note = "{$updatedCard['name']} card information modified.";
    if ($imageSynced) {
        $note .= " Image applied to all cards named {$updatedCard['name']} in set {$updatedCard['set_num']}.";
    }
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date'    => date('Y-m-d'),
        ':notes'   => $note,
    ]);

    sendJson(200, [
        'success'      => true,
        'message'      => $imageSynced ? 'Card updated. Image applied to matching cards.' : 'Card updated.',
        'image_synced' => $imageSynced,
        'card'         => $updatedCard,
    ]);
}

/*
------------------------------------------------------------
POST /api/cards/update-image
multipart/form-data: image, name, set_num, [replace]

Normal upload: fills only cards that have no image.
Retake (replace=1): the new photo overwrites the image on every card with this name and
set number, and the old image files are deleted once no card uses them.
------------------------------------------------------------
*/
if ($routePart === 'update-image') {
    if ($method !== 'POST') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    $name      = trim($_POST['name'] ?? '');
    $setNumber = formatSetNum($_POST['set_num'] ?? '');
    $replace   = ($_POST['replace'] ?? '') === '1';   // sent by the scanner on a retake

    $errors = [];
    if ($name === '')      $errors['name'] = 'Name is required.';
    if ($setNumber === '') $errors['set_num'] = 'Set number is required.';
    if (count($errors) > 0) {
        sendValidationErrors($errors);
    }

    // 1. Look before saving anything: nothing is written to disk or the database unless a card can take the image
    $counts = getImageCounts($name, $setNumber);

    if ($counts['total'] === 0) {
        sendJson(404, [
            'success' => false,
            'message' => "No card named \"{$name}\" with set number \"{$setNumber}\" was found.",
        ]);
    }

    if (!$replace && $counts['missing'] === 0) {
        sendJson(200, [
            'success'       => true,
            'updated'       => false,
            'cards_matched' => $counts['total'],
            'message'       => 'Every matching card already has an image. Nothing was changed.',
        ]);
    }

    // Retake: remember the photos about to be replaced so their files can be removed afterwards
    $oldUrls = $replace ? getCardImageUrls($name, $setNumber) : [];

    // 2. Save the new file
    $imageUrl = saveUploadedCardImage();

    // 3. Retake overwrites every matching card; a normal upload only fills the empty ones
    if ($replace) {
        PokeDatabase::executeSQL(
            "UPDATE cards SET image_url = :image_url
             WHERE name = :name AND set_num = :set_num",
            [':image_url' => $imageUrl, ':name' => $name, ':set_num' => $setNumber]
        );
    } else {
        PokeDatabase::executeSQL(
            "UPDATE cards SET image_url = :image_url
             WHERE name = :name AND set_num = :set_num
               AND (image_url IS NULL OR image_url = '')",
            [':image_url' => $imageUrl, ':name' => $name, ':set_num' => $setNumber]
        );
    }

    // 4. Confirm from the database how many cards now use the new file (no reliance on a return value)
    $updated = countCardsUsingImageFile(cardImageFileFromUrl($imageUrl));

    // Nothing changed (for example another request got there first): don't leave an unused file behind
    if ($updated === 0) {
        @unlink(CARD_UPLOAD_DIR . basename($imageUrl));
        sendJson(200, [
            'success' => true,
            'updated' => false,
            'message' => 'Matching cards already have an image. Nothing was changed.',
        ]);
    }

    // 5. Retake: delete each old photo file that no card uses any more.
    //    Only files this system created (32 hex characters + .jpg/.png) are ever deleted.
    $oldDeleted = 0;
    foreach ($oldUrls as $oldUrl) {
        $oldFile = cardImageFileFromUrl($oldUrl);
        if ($oldFile !== '' && countCardsUsingImageFile($oldFile) === 0) {
            $oldPath = CARD_UPLOAD_DIR . $oldFile;
            if (is_file($oldPath) && @unlink($oldPath)) {
                $oldDeleted++;
            }
        }
    }
    $replaced = count($oldUrls) > 0;

    $userInserting = getSessionUser();
    PokeDatabase::executeSQL(
        "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)",
        [
            ':user_id' => $userInserting['user_id'] ?? "System",
            ':date'    => date('Y-m-d'),
            ':notes'   => ($replaced ? "Image replaced" : "Image added")
                          . " on {$updated} card(s) named {$name} in set {$setNumber}.",
        ]
    );

    sendJson(200, [
        'success'           => true,
        'updated'           => true,
        'replaced'          => $replaced,
        'old_files_deleted' => $oldDeleted,
        'cards_updated'     => $updated,
        'image_url'         => $imageUrl,
        'message'           => $replaced
            ? "Photo replaced on {$updated} card(s)."
            : "Image applied to {$updated} card(s).",
    ]);
}


/*
------------------------------------------------------------
DELETE /api/cards/delete/{card_id}
------------------------------------------------------------
*/
if ($routePart === 'delete') {
    if ($method !== 'DELETE') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER]);

    $cardId = requireRouteId($subResource);
    $card = getCardById($cardId);

    if ($card === null) {
        sendJson(404, ['success' => false, 'message' => 'Card not found.']);
    }

    $exchange_check_sql = 'SELECT exchange_id FROM exchanged_cards WHERE card_id = :card_id LIMIT 1';
    $exchanges = PokeDatabase::getDataFromSQL($exchange_check_sql, [':card_id' => $cardId]);

    if (count($exchanges) > 0) {
        sendJson(409, ['success' => false, 'message' => 'Card is part of a transaction and cannot be deleted.']);
    }

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date' => date('Y-m-d'),
        ':notes' => "{$card['name']} card deleted.",
    ]);

    PokeDatabase::executeSQL('DELETE FROM cards WHERE card_id = :card_id', [':card_id' => $cardId]);

    sendJson(200, ['success' => true, 'message' => 'Card deleted.']);
}
sendJson(404, ['success' => false, 'message' => 'Endpoint not found.']);