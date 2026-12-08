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
$usersIndex = array_search('users', $parts, true);
$routePart = $usersIndex !== false ? ($parts[$usersIndex + 1] ?? null) : null;
$subResource = $usersIndex !== false ? ($parts[$usersIndex + 2] ?? null) : null;

function getUserById(int $userId): ?array
{
    $sql = 'SELECT user_id, email, first_name, last_name, role, date_registered FROM users WHERE user_id = :user_id';
    $rows = PokeDatabase::getDataFromSQL($sql, [':user_id' => $userId]);
    return $rows[0] ?? null;
}

/*
------------------------------------------------------------
POST /api/users/register
------------------------------------------------------------
*/
if ($routePart === 'register') {
    if ($method !== 'POST') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    $data = getJsonBody();
    $email = trim((string)($data['email'] ?? ''));
    $userpassword = (string)($data['password'] ?? '');
    $firstName = trim((string)($data['first_name'] ?? ''));
    $lastName = trim((string)($data['last_name'] ?? ''));

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sendJson(400, ['success' => false, 'message' => 'A valid email address is required.']);
    }

    if (strlen($userpassword) < 8) {
        sendJson(400, ['success' => false, 'message' => 'Password must be at least 8 characters long.']);
    }

    // first_name and last_name are NOT NULL in the users table
    if ($firstName === '' || $lastName === '') {
        sendJson(400, ['success' => false, 'message' => 'First and last name are required.']);
    }

    $check_sql = 'SELECT user_id FROM users WHERE email = :email';
    $check_params = [':email' => $email];
      
    $user_already_exist_results = PokeDatabase::getDataFromSQL($check_sql,$check_params);

    if (count($user_already_exist_results)>0) {
        sendJson(409, ['success' => false, 'message' => 'That email address is already registered.']);
    }
    $insert_user_sql = "INSERT INTO users
    (email, first_name, last_name, date_registered, password, role)
    VALUES
    (:email, :first_name, :last_name, :date_registered, :password, 'user')";

    $insert_params = [
        ':email' => $email,
        ':first_name' => $firstName,
        ':last_name' => $lastName,
        ':date_registered' => date('Y-m-d'),
        ':password' => password_hash($userpassword, PASSWORD_DEFAULT),
    ];

    $userId = (int)PokeDatabase::executeSQL($insert_user_sql, $insert_params, true);

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userId,
        ':date' => date('Y-m-d'),
        ':notes' => "New user registered: {$firstName} {$lastName} ({$email})",
    ]);
    #TODO: Manage session tokens in the DB eventually

    $user_data = getUserById($userId);


    sendJson(201, [
        'success' => true,
        'message' => 'Registration successful.',
        'user' => $user_data,
    ]);
}

/*
------------------------------------------------------------
POST /api/users/login
------------------------------------------------------------
*/
if ($routePart === 'login') {
    if ($method !== 'POST') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    $data = getJsonBody();
    $email = trim((string)($data['email'] ?? ''));
    $userpassword = (string)($data['password'] ?? '');

    // archived is a BIT column, which PDO returns as a binary string, so compare it in SQL
    $user_login_sql = 'SELECT user_id, password, archived = 1 AS archived FROM users WHERE email = :email LIMIT 1';
    $login_params = [':email' => $email];
    $records = PokeDatabase::getDataFromSQL($user_login_sql,$login_params);
    $record = $records[0] ?? null;
    if (!$record || !password_verify($userpassword, $record['password'])) {
        sendJson(401, [
            'success' => false,
            'message' => 'Invalid email or password.'
        ]);
    }

    if ((int)$record['archived'] === 1) {
        sendJson(403, ['success' => false, 'message' => 'This account has been archived.']);
    }

    deleteExpiredSessions();

    // Manage cookie session token
    $token = bin2hex(random_bytes(32));

    $insert_session_sql = 'INSERT INTO api_sessions
    (user_id, token_hash, created_at, ended_at)
    VALUES
    (:user_id, :token_hash, NOW(), NOW() + INTERVAL ' . SESSION_LIFETIME_SECONDS . ' SECOND)';

    PokeDatabase::executeSQL($insert_session_sql, [
        ':user_id' => (int)$record['user_id'],
        ':token_hash' => hashSessionToken($token),
    ]);

    setSessionCookie($token, time() + SESSION_LIFETIME_SECONDS);

    $user_data = getUserById((int)$record['user_id']);

    sendJson(200, [
        'success' => true,
        'message' => 'Login successful.',
        'user' => $user_data,
    ]);
}

/*
------------------------------------------------------------
POST /api/users/logout
------------------------------------------------------------
*/
if ($routePart === 'logout') {
    if ($method !== 'POST') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
    // End the session by deleting it
    $token = $_COOKIE[SESSION_COOKIE] ?? '';

    if (is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token)) {
        PokeDatabase::executeSQL(
            'DELETE FROM api_sessions WHERE token_hash = :token_hash',
            [':token_hash' => hashSessionToken($token)]
        );
    }

    deleteExpiredSessions();

    setSessionCookie('', time() - 3600);
    sendJson(200, ['success' => true, 'message' => 'Logout successful.']);
}

/*
------------------------------------------------------------
GET /api/users/list?page=&per_page=
Paged like /api/transactions/get (20 per page by default, max 100).
------------------------------------------------------------
*/
if ($routePart === 'list') {
    if ($method !== 'GET') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER]);

    $perPage = max(1, min(100, (int)($_GET['per_page'] ?? 20)));
    $page = max(1, (int)($_GET['page'] ?? 1));

    $countRows = PokeDatabase::getDataFromSQL('SELECT COUNT(*) AS total FROM users WHERE archived = 0');
    $total = (int)($countRows[0]['total'] ?? 0);

    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);   // past the end gives the last page

    // user_id breaks ties so no one shows on two pages; ints, so safe to put in the SQL directly
    $list_users_sql = 'SELECT user_id, email, first_name, last_name, role FROM users WHERE archived = 0 ORDER BY last_name, first_name, user_id'
        . ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage);
    $users = PokeDatabase::getDataFromSQL($list_users_sql);

    sendJson(200, [
        'success'     => true,
        'count'       => count($users),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
        'users'       => $users,
    ]);
}

/*
------------------------------------------------------------
PUT /api/users/role/{user_id}
------------------------------------------------------------
*/
if ($routePart === 'role') {
    if ($method !== 'PUT') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER]);

    $userId = requireRouteId($subResource);

    if (getUserById($userId) === null) {
        sendJson(404, ['success' => false, 'message' => 'User not found.']);
    }

    $data = getJsonBody();
    $role = is_string($data['role'] ?? null) ? strtolower(trim($data['role'])) : '';

    if (!in_array($role, [ROLE_USER, ROLE_EMPLOYEE, ROLE_MANAGER], true)) {
        sendValidationErrors(['role must be one of: user, employee, manager.']);
    }

    PokeDatabase::executeSQL('UPDATE users SET role = :role WHERE user_id = :user_id', [
        ':role' => $role,
        ':user_id' => $userId,
    ]);

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date' => date('Y-m-d'),
        ':notes' => "User ID {$userId} role updated to {$role} by manager",
    ]);

    sendJson(200, [
        'success' => true,
        'message' => 'User role updated.',
        'user' => getUserById($userId),
    ]);
}

/*
------------------------------------------------------------
PUT /api/users/archive/{user_id}
------------------------------------------------------------
*/
if ($routePart === 'archive') {
    if ($method !== 'PUT') {
        sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    requireRole([ROLE_MANAGER]);

    $userId = requireRouteId($subResource);

    if (getUserById($userId) === null) {
        sendJson(404, ['success' => false, 'message' => 'User not found.']);
    }

    $data = getJsonBody();
    $archived = parseBoolFlag($data['archived'] ?? null);

    if ($archived === null) {
        sendValidationErrors(['archived must be true/false or 1/0.']);
    }

    // CAST so the BIT column gets the number, not the character '1' that PDO binds
    PokeDatabase::executeSQL('UPDATE users SET archived = CAST(:archived AS UNSIGNED) WHERE user_id = :user_id', [
        ':archived' => $archived,
        ':user_id' => $userId,
    ]);

    $audit_sql = "INSERT INTO audits (user_id, `date`, notes) VALUES (:user_id, :date, :notes)";
    $userInserting = getSessionUser();
    PokeDatabase::executeSQL($audit_sql, [
        ':user_id' => $userInserting['user_id'] ?? "System",
        ':date' => date('Y-m-d'),
        ':notes' => "User account " . ($archived ? 'archived' : 'unarchived') . " by manager.",
    ]);

    sendJson(200, [
        'success' => true,
        'message' => $archived === 1 ? 'User archived.' : 'User unarchived.',
        'user' => getUserById($userId),
    ]);
}
