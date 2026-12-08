<?php

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

require_once __DIR__ . "/../../includes/config.php";
require_once __DIR__ . "/../../includes/PokeDatabase.php";
require_once __DIR__ . "/../../includes/json_functions.php";
require_once __DIR__ . '/../api_functions.php';

$method = $_SERVER['REQUEST_METHOD'];

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$parts = explode('/', trim($path, '/'));
$inventoryIndex = array_search('inventory_tracker', $parts, true);
$routePart = $inventoryIndex !== false ? ($parts[$inventoryIndex + 1] ?? null) : null;
$subResource = $inventoryIndex !== false ? ($parts[$inventoryIndex + 2] ?? null) : null;

/*
------------------------------------------------------------
POST /api/inventory_tracker/add
------------------------------------------------------------
*/
if ($routePart === 'add') {
    if ($method !== 'POST') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER]);

    $insert_inventory_sql = 'INSERT INTO inventory_tracker
    (`date`, total_value)
    VALUES
    (:date, :total_value)';

    $date = getDatabaseToday();

    // Only one snapshot per day
    if (hasInventoryForDate($date)) {
        sendJson(409, [
            'success' => false,
            'message' => 'Inventory has already been updated today. Try again tomorrow.',
        ]);
    }

    $total_val_sql = 'SELECT SUM(price) AS total_value FROM cards';
    $total_value = PokeDatabase::getDataFromSQL($total_val_sql, [])[0]['total_value'] ?? 0;

    $invId = (int)PokeDatabase::executeSQL($insert_inventory_sql, [
        ':date' => $date,
        ':total_value' => $total_value,
    ], true);

    if ($invId === 0) {
        error_log('Inventory insert failed');
        sendJson(500, ['success' => false, 'message' => 'Insert failed.']);
    }

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date' => date('Y-m-d'),
        ':notes' => "New entry added to inventory tracker.",
    ]);

    sendJson(201, [
        'success' => true,
        'message' => 'Inventory snapshot added.',
        'inventory' => getInventoryById($invId),
    ]);
}

/*
------------------------------------------------------------
PUT /api/inventory_tracker/update/{inv_id}
------------------------------------------------------------
*/
if ($routePart === 'update') {
    if ($method !== 'PUT') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER]);

    $invId = requireRouteId($subResource);

    if (getInventoryById($invId) === null) {
        sendJson(404, ['success' => false, 'message' => 'Inventory snapshot not found.']);
    }

    $data = getJsonBody();
    [$fields, $errors] = validateInventoryFields($data, true);

    if (count($errors) > 0) {
        sendValidationErrors($errors);
    }

    if (count($fields) === 0) {
        sendJson(400, ['success' => false, 'message' => 'No inventory fields were provided to update.']);
    }

    [$update_sql, $update_params] = buildUpdateQuery('inventory_tracker', 'inv_id', $invId, $fields);
    PokeDatabase::executeSQL($update_sql, $update_params);

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date' => date('Y-m-d'),
        ':notes' => "Inventory snapshot updated for inv_id {$invId}.",
    ]);

    sendJson(200, [
        'success' => true,
        'message' => 'Inventory snapshot updated.',
        'inventory' => getInventoryById($invId),
    ]);
}

/*
------------------------------------------------------------
GET /api/inventory_tracker/get
------------------------------------------------------------
*/
if ($routePart === 'get') {
    if ($method !== 'GET') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
    requireRole([ROLE_MANAGER]);
    $inventory = getAllInventory();
    $today = getDatabaseToday();

    sendJson(200, [
        'success' => true,
        'inventory' => $inventory,
        'today' => $today,
        'updated_today' => hasInventoryForDate($today),
    ]);
}

/*
------------------------------------------------------------
DELETE /api/inventory_tracker/delete/{inv_id}
------------------------------------------------------------
*/
if ($routePart === 'delete') {
    if ($method !== 'DELETE') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER]);

    $invId = requireRouteId($subResource);

    if (getInventoryById($invId) === null) {
        sendJson(404, ['success' => false, 'message' => 'Inventory snapshot not found.']);
    }

    PokeDatabase::executeSQL('DELETE FROM inventory_tracker WHERE inv_id = :inv_id', [':inv_id' => $invId]);

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date' => date('Y-m-d'),
        ':notes' => "Inventory snapshot deleted for inv_id {$invId}.",
    ]);

    sendJson(200, ['success' => true, 'message' => 'Inventory snapshot deleted.']);
}


sendJson(404, ['success' => false, 'message' => 'Endpoint not found.']);

/*
------------------------------------------------------------
Helpers
------------------------------------------------------------
*/

// Returns [$fields, $errors]. With $partial = true only the fields sent are checked (used by updates).
function validateInventoryFields(array $data, bool $partial): array
{
    $fields = [];
    $errors = [];

    if (array_key_exists('date', $data)) {
        if (!isValidDate($data['date'])) {
            $errors[] = 'date must be a date formatted YYYY-MM-DD.';
        } else {
            $fields['date'] = $data['date'];
        }
    } elseif (!$partial) {
        $errors[] = 'date is required.';
    }

    if (array_key_exists('total_value', $data)) {
        if (!is_numeric($data['total_value']) || (float)$data['total_value'] < 0) {
            $errors[] = 'total_value must be a non-negative number.';
        } else {
            $fields['total_value'] = (float)$data['total_value'];
        }
    } elseif (!$partial) {
        $errors[] = 'total_value is required.';
    }

    return [$fields, $errors];
}

function getInventoryById(int $invId): ?array
{
    $sql = 'SELECT inv_id, `date`, total_value FROM inventory_tracker WHERE inv_id = :inv_id';
    $rows = PokeDatabase::getDataFromSQL($sql, [':inv_id' => $invId]);

    return $rows[0] ?? null;
}

function getAllInventory(): array
{
    $sql = 'SELECT inv_id, `date`, total_value FROM inventory_tracker';
    return PokeDatabase::getDataFromSQL($sql, []);
}

// The database's current date, so the PHP and MySQL time zones can't disagree about "today".
function getDatabaseToday(): string
{
    return PokeDatabase::getDataFromSQL('SELECT CURDATE() AS today', [])[0]['today'] ?? date('Y-m-d');
}

function hasInventoryForDate(string $date): bool
{
    $sql = 'SELECT 1 FROM inventory_tracker WHERE `date` = :date LIMIT 1';
    return count(PokeDatabase::getDataFromSQL($sql, [':date' => $date])) > 0;
}
