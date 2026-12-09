<?php
    require_once __DIR__ . "/includes/auth_cookie.php";
    requirePageRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    require_once __DIR__ . "/includes/config.php";
    include "includes/header.php";
    include "navigation.php";
    require_once __DIR__ . "/includes/functions.php";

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

    $url = rtrim($mainURL, "/") . "/api/inventory_tracker/get";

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

    $inv = [];
    $updatedToday = false;
    if (is_array($result) && ($result["success"] ?? false) === true) {
        $inv = $result["inventory"] ?? [];
        $updatedToday = ($result["updated_today"] ?? false) === true;
    } elseif ($error === "") {
        $error = $result["message"] ?? "Unable to load inventory tracker data.";
    }

    $searchFields = ['name', 'set', 'set_num', 'rarity', 'condition', 'lang'];

    $filters = [];
    foreach ($searchFields as $field) {
        $value = trim($_GET[$field] ?? '');
        if ($value !== '') {
            $filters[$field] = $value;
        }
    }

    $perPage = 20;
    $page    = max(1, (int)($_GET['page'] ?? 1));

    $transDataUrl = $mainURL . "/api/transactions/get?"
        . http_build_query($filters + ['page' => $page, 'per_page' => $perPage]);
    $transResponse = getJSONFromURL($transDataUrl);

    $transaction = $transResponse['transaction'] ?? [];
    $total       = (int)($transResponse['total'] ?? 0);
    $page        = (int)($transResponse['page'] ?? 1);
    $totalPages  = (int)($transResponse['total_pages'] ?? 1);

    // Link to another page of the same search (keeps date, total_value and the card filters)
    $pageUrl = function (int $p) {
        return htmlspecialchars('?' . http_build_query(array_merge($_GET, ['page' => $p])) . '#transactions', ENT_QUOTES);
    };

    // Pages
    $pager = "";
    if ($totalPages > 1) {
        $link = function ($label, $target, $disabled = false, $current = false) use ($pageUrl) {
            if ($disabled) {
                return "<span class='page-btn disabled'>$label</span>";
            }
            return "<a class='page-btn" . ($current ? " current" : "") . "' href='" . $pageUrl($target) . "'"
                . ($current ? " aria-current='page'" : "") . ">$label</a>";
        };

        $pager .= $link("&laquo; Prev", $page - 1, $page <= 1);

        $last = 0;
        for ($i = 1; $i <= $totalPages; $i++) {
            if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2) {
                if ($last && $i - $last > 1) {
                    $pager .= "<span class='page-gap'>&hellip;</span>";
                }
                $pager .= $link($i, $i, false, $i === $page);
                $last = $i;
            }
        }

        $pager .= $link("Next &raquo;", $page + 1, $page >= $totalPages);
    }

    $firstShown = $total > 0 ? ($page - 1) * $perPage + 1 : 0;
    $lastShown  = $total > 0 ? $firstShown + count($transaction) - 1 : 0;
    

    $date      = trim($_GET['date'] ?? date('Y-m-d', strtotime('-14 days')));
    $total_val = trim($_GET['total_value'] ?? '');

    // First and last moment of the month containing the selected date
    $ts         = strtotime($date) ?: time();
    $monthStart = strtotime(date('Y-m-d 00:00:00', $ts));
    $monthEnd   = strtotime('+1 month 23:59:59', $monthStart); 

    // Sum total_value per logged date (days with no rows never get a key)
    $totals = [];

    foreach ($inv as $row) {
        $rowTs = strtotime($row['date'] ?? '');
        if (!$rowTs || $rowTs < $monthStart || $rowTs > $monthEnd) {
            continue;
        }
        $rowVal = (float)($row['total_value'] ?? 0);
        if ($total_val !== '' && $rowVal < (float)$total_val) {
            continue;
        }
        $key = date('Y-m-d', $rowTs);
        $totals[$key] = ($totals[$key] ?? 0) + $rowVal;
    }

    ksort($totals); // chronological order

    $labels = array_map(fn($d) => date('M j', strtotime($d)), array_keys($totals));
    $values = array_values($totals);

    $jsonLabels = htmlspecialchars(json_encode($labels), ENT_QUOTES, 'UTF-8');
    $jsonValues = htmlspecialchars(json_encode($values), ENT_QUOTES, 'UTF-8');
?>


<div id="main">
    <?php include "manager.php"; ?>
    <h2 style="text-align:center">Total Value Over Time</h2>

    <form method="get" id="chartFilterForm" style="text-align:center; margin-bottom:1rem;">
        <label for="date">Sales since date:</label>
        <input type="date" id="date" name="date" value="<?php echo htmlspecialchars($date); ?>">
        <input type="number" step="0.01" name="total_value" placeholder="Min total value"
               value="<?php echo htmlspecialchars($total_val); ?>">
    </form>

    <div class="chart-container">
        <canvas id="myLineChart"
                data-labels="<?php echo $jsonLabels; ?>"
                data-values="<?php echo $jsonValues; ?>">
        </canvas>
    </div>
    <!-- temporary button to update rows for inventory_tracker -->
    <button id="updateInventoryBtn" <?= $updatedToday ? 'disabled' : '' ?>>Update Value Tracker</button>
    <p id="updateInventoryError" class="error" <?= $updatedToday ? '' : 'hidden' ?>>
        <?= $updatedToday ? 'Inventory has already been updated today. Try again tomorrow.' : '' ?>
    </p>

    <h2 style="text-align:center">Recent Transactions</h2>

    <!-- Card search, just above the table -->
    <form method="get" id="searchForm">
        <div class="search-row">
            <input type="text" name="name" placeholder="Card name"
                   value="<?= htmlspecialchars($_GET['name'] ?? '') ?>">
            <input type="text" name="set" placeholder="Set"
                   value="<?= htmlspecialchars($_GET['set'] ?? '') ?>">
            <input type="text" name="set_num" placeholder="Set #"
                   value="<?= htmlspecialchars($_GET['set_num'] ?? '') ?>">
            <input type="text" name="condition" placeholder="Condition"
                   value="<?= htmlspecialchars($_GET['condition'] ?? '') ?>">
            <input type="text" name="lang" placeholder="Language"
                   value="<?= htmlspecialchars($_GET['lang'] ?? '') ?>">
        </div>

        <div class="search-row">
            <?php if ($date !== ''): ?>
                <input type="hidden" name="date" value="<?= htmlspecialchars($date) ?>">
            <?php endif; ?>
            <?php if ($total_val !== ''): ?>
                <input type="hidden" name="total_value" value="<?= htmlspecialchars($total_val) ?>">
            <?php endif; ?>
            <button type="submit">Search</button>
            <a class="clear-link" href="<?= htmlspecialchars(strtok($_SERVER['REQUEST_URI'], '?')) ?>">Clear</a>
        </div>
    </form>

    <p class="result-count" style="text-align:center">
        <?= $total > 0 ? "Showing $firstShown&ndash;$lastShown of $total" : "" ?>
    </p>

    <div class="table-container">
        <table id="transactionTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Date</th>
                    <th>Name</th>
                    <th>Cards Received</th>
                    <th>Cards Sold</th>
                    <th>Card Value</th>
                    <th>Transaction Type</th>
                    <th>Price sold/bought for</th>
                </tr>
            </thead>

            <tbody>
                <?php if (empty($transaction)): ?>
                    <tr><td colspan="8" style="text-align:center">No transactions found.</td></tr>
                <?php endif; ?>

                <?php foreach ($transaction as $row):
                    $received = (int)($row['received_count'] ?? 0);
                    $sold     = (int)($row['card_count'] ?? 0) - $received;
                    $type     = $received > 0 && $sold > 0 ? 'Trade' : ($received > 0 ? 'Received' : ($sold > 0 ? 'Sold' : ''));
                ?>
                    <tr>
                        <td><?= htmlspecialchars($row['trans_id']) ?></td>
                        <td><?= htmlspecialchars($row['date']) ?></td>
                        <td><?= htmlspecialchars($row['user_name'] ?? $row['user_id']) ?></td>
                        <td class="card-names"><?= htmlspecialchars($row['received_names'] ?? '') ?></td>
                        <td class="card-names"><?= htmlspecialchars($row['sold_names'] ?? '') ?></td>
                        <td><?= htmlspecialchars("$" . number_format($row['total_card_value'], 2)) ?></td>
                        <td><?= $type ?></td>
                        <td><?= htmlspecialchars(($row['sold_for'] < 0 ? $row['sold_for'] * -1 : $row['sold_for']) ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="pagination" style="text-align:center; margin:16px 0;"><?= $pager ?></div>
</div>

<!-- Chart.js first, then your script (defer keeps the order) -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="<?= asset('profitTracker.js') ?>" defer></script>

<?php
    include "includes/footer.php";
?>