<?php

/*
------------------------------------------------------------
Card helpers shared by /api/cards and /api/transactions
------------------------------------------------------------
*/

const CARD_REQUIRED_TEXT_FIELDS = ['name', 'set', 'set_num', 'lang'];
const CARD_OPTIONAL_TEXT_FIELDS = ['condition', 'printing', 'grade'];
const CARD_TEXT_MAX_LENGTH = 45;

const CARD_SELECT_COLUMNS = 'card_id, `name`, `set`, set_num, lang, price, price_date, `condition`, printing, grade, image_url';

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

    return [$fields, $errors];
}

// Expects $fields to have passed validateCardFields($data, false)
function insertCard(array $fields): int
{
    $insert_card_sql = 'INSERT INTO cards
    (`name`, `set`, set_num, lang, price, price_date, `condition`, printing, grade)
    VALUES
    (:name, :set, :set_num, :lang, :price, :price_date, :condition, :printing, :grade)';

    $insert_params = [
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
const CARD_UPLOAD_DIR = __DIR__ . "\..\..\uploads\cards\\";
const CARD_UPLOAD_URL = "uploads\cards\\"; // what gets stored as image_url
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

function countCardsWithoutImage(string $name, string $setNumber): int
{
    $result = PokeDatabase::getDataFromSQL(
        "SELECT COUNT(*) AS total FROM cards
         WHERE name = :name AND set_num = :set_num
           AND (image_url IS NULL OR image_url = '')",
        [':name' => $name, ':set_num' => $setNumber]
    );

    // Adjust to whatever your executeSQL returns for SELECTs
    return (int)($result[0]['total'] ?? 0);
}