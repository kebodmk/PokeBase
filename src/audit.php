<?php
    require_once __DIR__ . "/includes/auth_cookie.php";
    requirePageRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    include "includes/header.php";
    include "navigation.php";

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

    $perPage = 20;
    $page    = max(1, (int)($_GET['page'] ?? 1));

    $url = rtrim($mainURL, "/") . "/api/audits/get?" . http_build_query(['page' => $page, 'per_page' => $perPage]);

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

    $audit = [];
    if (is_array($result) && ($result["success"] ?? false) === true) {
        $audit = $result["audits"];
    } elseif ($error === "") {
        $error = $result["message"] ?? "Unable to load audit log data.";
    }

    $total      = (int)($result['total'] ?? 0);
    $page       = (int)($result['page'] ?? 1);
    $totalPages = (int)($result['total_pages'] ?? 1);

    $firstShown = $total > 0 ? ($page - 1) * $perPage + 1 : 0;
    $lastShown  = $total > 0 ? $firstShown + count($audit) - 1 : 0;

?>
<div id = "main">
    <?php include "manager.php"; ?>
    <h1 style = "text-align:center">Audit Log</h1>
    <p class="result-count" style="text-align:center">
        <?= $total > 0 ? "Showing $firstShown&ndash;$lastShown of $total" : "" ?>
    </p>
    <div class="table-container" style = "display: flex; justify-content: center; align-items: center;">
        <table id="auditTable">
            <thead>
                <tr>
                    <th>AUDIT ID</th>
                    <th>USER</th>
                    <th>Date</th>
                    <th>Notes</th>
                </tr>
            </thead>

            <tbody>
                <?php if (empty($audit)): ?>
                    <tr><td colspan="4" style="text-align:center">No audits found.</td></tr>
                <?php endif; ?>

                <?php foreach ($audit as $row): ?>

                    <tr>
                        <td>
                            <?= htmlspecialchars($row['audit_id']) ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($row['User']) ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($row['date']) ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($row['notes']) ?>
                        </td>
                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>
    </div>
    <div class="pagination" style="text-align:center; margin:16px 0;"><?= pagination($page, $totalPages) ?></div>
</div>
<?php
    include "includes/footer.php";
?>