<?php

/*
------------------------------------------------------------
Card helpers shared by /api/cards and /api/transactions
------------------------------------------------------------
*/

const CARD_REQUIRED_TEXT_FIELDS = ['name', 'set', 'set_num', 'lang'];
const CARD_OPTIONAL_TEXT_FIELDS = ['condition', 'printing', 'grade'];
const CARD_JUSTTCG_FIELDS = ['justtcg_card_id', 'justtcg_variant_id'];
const CARD_JUSTTCG_ID_MAX_LENGTH = 100;
const CARD_TEXT_MAX_LENGTH = 45;

const CARD_SELECT_COLUMNS = 'justtcg_card_id, justtcg_variant_id, card_id, `name`, `set`, set_num, lang, price, price_date, `condition`, printing, grade, image_url';

// Returns [$fields, $errors]. With $partial = true only the fields sent are checked (used by updates).
function validateCardFields(array $data, bool $partial): array
{
    $fields = [];
    $errors = [];

    foreach (CARD_REQUIRED_TEXT_FIELDS as $field) {
        if (!array_key_exists($field, $data)) {
            if (!$partial) {
                $errors[] = "$field is required.";
            }
            continue;
        }

        $value = trim((string)$data[$field]);
        if ($value === '') {
            $errors[] = "$field cannot be empty.";
        } elseif (strlen($value) > CARD_TEXT_MAX_LENGTH) {
            $errors[] = "$field must be " . CARD_TEXT_MAX_LENGTH . ' characters or fewer.';
        } else {
            $fields[$field] = $value;
        }
    }

    if (array_key_exists('price', $data)) {
        if (!is_numeric($data['price']) || (float)$data['price'] < 0) {
            $errors[] = 'price must be a non-negative number.';
        } else {
            $fields['price'] = (float)$data['price'];
        }
    } elseif (!$partial) {
        $errors[] = 'price is required.';
    }

    if (array_key_exists('price_date', $data)) {
        if (!isValidDate($data['price_date'])) {
            $errors[] = 'price_date must be a date formatted YYYY-MM-DD.';
        } else {
            $fields['price_date'] = $data['price_date'];
        }
    } elseif (!$partial) {
        $errors[] = 'price_date is required.';
    }

    foreach (CARD_OPTIONAL_TEXT_FIELDS as $field) {
        if (!array_key_exists($field, $data)) {
            continue;
        }

        $value = $data[$field] === null ? '' : trim((string)$data[$field]);
        if (strlen($value) > CARD_TEXT_MAX_LENGTH) {
            $errors[] = "$field must be " . CARD_TEXT_MAX_LENGTH . ' characters or fewer.';
        } else {
            $fields[$field] = $value !== '' ? $value : null;
        }
    }

    foreach (CARD_JUSTTCG_FIELDS as $field) {
    if (!array_key_exists($field, $data)) {
        continue;
    }
    $value = $data[$field] === null ? '' : trim((string)$data[$field]);
    if (strlen($value) > CARD_JUSTTCG_ID_MAX_LENGTH) {
        $errors[] = "$field must be " . CARD_JUSTTCG_ID_MAX_LENGTH . ' characters or fewer.';
    } else {
        $fields[$field] = $value !== '' ? $value : null;
    }
}

    return [$fields, $errors];
}

// Expects $fields to have passed validateCardFields($data, false)
function insertCard(array $fields): int
{
    $insert_card_sql = 'INSERT INTO cards
    (justtcg_card_id, justtcg_variant_id, `name`, `set`, set_num, lang, price, price_date, `condition`, printing, grade)
    VALUES
    (:justtcg_card_id, :justtcg_variant_id, :name, :set, :set_num, :lang, :price, :price_date, :condition, :printing, :grade)';

    $insert_params = [
        ':justtcg_card_id' => $fields['justtcg_card_id'] ?? null,
        ':justtcg_variant_id' => $fields['justtcg_variant_id'] ?? null,
        ':name' => $fields['name'],
        ':set' => $fields['set'],
        ':set_num' => $fields['set_num'],
        ':lang' => $fields['lang'],
        ':price' => $fields['price'],
        ':price_date' => $fields['price_date'],
        ':condition' => $fields['condition'] ?? null,
        ':printing' => $fields['printing'] ?? null,
        ':grade' => $fields['grade'] ?? null,
    ];

    return (int)PokeDatabase::executeSQL($insert_card_sql, $insert_params, true);
}

function getCardById(int $cardId): ?array
{
    $sql = 'SELECT ' . CARD_SELECT_COLUMNS . ' FROM cards WHERE card_id = :card_id';
    $rows = PokeDatabase::getDataFromSQL($sql, [':card_id' => $cardId]);

    return $rows[0] ?? null;
}

function getCardByName(string $cardName): ?array
{
    $sql = 'select ' . CARD_SELECT_COLUMNS .' FROM cards WHERE name LIKE :card_name%';
    $rows = PokeDatabase::getDataFromSQL($sql, [':card_name' => $cardName]);

    return $rows[0] ?? null;
}

function getCardByParams(string $cardName, string $set = null, string $print = null): ?array
{
    $sql = 'SELECT ' . CARD_SELECT_COLUMNS .' FROM cards WHERE name LIKE :card_name%';
    if($set !== null){
        $sql .= ' AND set = :set';
    }
    if($print !== null){
        $sql .= ' AND printing = :grade';
    }
    $rows = PokeDatabase::getDataFromSQL($sql, [':card_name' => $cardName]);
    return $rows[0] ?? null;
}
/**
 * Copies an image URL to every other card with the same name and set number.
 * Returns nothing; failures throw like any other executeSQL call.
 */
function syncImageToMatchingCards(array $card, string $imageUrl): void
{
    $sql = "UPDATE cards
            SET image_url = :image_url
            WHERE name = :name
              AND set_num = :set_num
              AND card_id <> :card_id";

    PokeDatabase::executeSQL($sql, [
        ':image_url'  => $imageUrl,
        ':name'       => $card['name'],
        ':set_num' => $card['set_num'],
        ':card_id'    => $card['card_id'],
    ]);
}
// Forward slashes work on both Windows and Linux. Backslashes only work on Windows: on a Linux host
// (like Hostinger) they become part of the file name and the photo never reaches the uploads folder.
const CARD_UPLOAD_DIR = __DIR__ . "/../../uploads/cards/";
const CARD_UPLOAD_URL = "uploads/cards/"; // what gets stored as image_url
const CARD_MAX_BYTES  = 5 * 1024 * 1024;

/**
 * Validates and saves the uploaded image. Returns the URL to store.
 * Sends a JSON error and exits if anything is wrong.
 */
function saveUploadedCardImage(): string
{
    if (!isset($_FILES['image'])) {
        sendJson(400, ['success' => false, 'message' => 'No image received.']);
    }

    $file = $_FILES['image'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        // 1 = larger than upload_max_filesize in php.ini
        sendJson(400, ['success' => false, 'message' => 'Upload error code ' . $file['error']]);
    }
    if ($file['size'] > CARD_MAX_BYTES) {
        sendJson(413, ['success' => false, 'message' => 'Image too large.']);
    }

    // Check the real file type, not what the client claims
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
    if (!isset($allowed[$mime])) {
        sendJson(415, ['success' => false, 'message' => 'Only JPEG or PNG allowed.']);
    }

    if (!is_dir(CARD_UPLOAD_DIR) && !mkdir(CARD_UPLOAD_DIR, 0755, true)) {
        sendJson(500, ['success' => false, 'message' => 'Upload folder could not be created.']);
    }
    if (!is_writable(CARD_UPLOAD_DIR)) {
        sendJson(500, ['success' => false, 'message' => 'Upload folder is not writable by the web server.']);
    }

    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], CARD_UPLOAD_DIR . $name)) {
        sendJson(500, ['success' => false, 'message' => 'Could not save file.']);
    }

    return CARD_UPLOAD_URL . $name;
}

/**
 * First row of a SELECT result, whatever executeSQL hands back
 * (a PDOStatement, a list of rows, or a single row).
 */
function firstRow($result): array
{
    if (is_array($result)) {
        return (isset($result[0]) && is_array($result[0])) ? $result[0] : $result;
    }
    return [];
}
 
/**
 * Returns the bare file name if $url looks like a file saveUploadedCardImage() created
 * (32 hex characters + .jpg/.png), or '' otherwise. Used before trusting a client-supplied
 * URL for anything, including matching or deleting a file. Works with / or \ separators.
 */
function cardImageFileFromUrl(string $url): string
{
    $file = basename(str_replace('\\', '/', trim($url)));
    return preg_match('/^[a-f0-9]{32}\.(jpg|png)$/', $file) ? $file : '';
}

/**
 * How many cards match this name and set number, and how many of those still have no image.
 */
function getImageCounts(string $name, string $setNumber): array
{
    $row = firstRow(PokeDatabase::getDataFromSQL(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(image_url IS NULL OR image_url = ''), 0) AS missing
         FROM cards
         WHERE name = :name AND set_num = :set_num",
        [':name' => $name, ':set_num' => $setNumber]
    ));

    return [
        'total'   => (int)($row['total'] ?? 0),
        'missing' => (int)($row['missing'] ?? 0),
    ];
}

/**
 * The distinct image URLs currently stored on the cards with this name and set number.
 */
function getCardImageUrls(string $name, string $setNumber): array
{
    $rows = PokeDatabase::getDataFromSQL(
        "SELECT DISTINCT image_url FROM cards
         WHERE name = :name AND set_num = :set_num
           AND image_url IS NOT NULL AND image_url <> ''",
        [':name' => $name, ':set_num' => $setNumber]
    );

    return is_array($rows) ? array_column($rows, 'image_url') : [];
}

/** How many cards currently use the image with this bare file name. */
function countCardsUsingImageFile(string $file): int
{
    if ($file === '') {
        return 0;   // never run an empty pattern: '%' would match every card
    }

    $row = firstRow(PokeDatabase::getDataFromSQL(
        "SELECT COUNT(*) AS total FROM cards WHERE image_url LIKE :file_like",
        [':file_like' => '%' . $file]
    ));

    return (int)($row['total'] ?? 0);
}