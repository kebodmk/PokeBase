<?php
    require_once __DIR__ . "/includes/config.php";
    require_once __DIR__ . "/includes/functions.php";

    // Only runs for search requests from search.js; inventory.php just includes this file
    if (isset($_GET['query'])) {
        $search_string     = trim($_GET['query']);
        $search_set_string = trim($_GET['set_num'] ?? '');
        $selected_Set      = trim($_GET['set'] ?? '');
        $selected_Print    = trim($_GET['printing'] ?? '');
        $page              = max(1, (int)($_GET['page'] ?? 1));

        $h = function ($value) {
            return htmlspecialchars((string)($value ?? ''), ENT_QUOTES);
        };

        // The API does the filtering and paging now (20 cards per page)
        $apiParams = [
            'in_inventory'      => 1,
            'dedupe'            => 1,
            'name'              => $search_string,
            'set_num_contains'  => $search_set_string,
            'set'               => $selected_Set,
            'printing'          => $selected_Print,
            'page'              => $page,
            'per_page'          => 20,
        ];
        $cardResponse = getJSONFromURL($mainURL . "/api/cards/search?" . http_build_query($apiParams));

        $cards      = $cardResponse["cards"] ?? [];
        $total      = (int)($cardResponse["total"] ?? 0);
        $page       = (int)($cardResponse["page"] ?? 1);
        $totalPages = (int)($cardResponse["total_pages"] ?? 1);

        $rows = "";
        foreach ($cards as $card) {
            // Same address the card page builds: site address + stored path
            $imageHtml = "<span class='result-thumb result-thumb-empty'>No image</span>";
            if (!empty($card["image_url"])) {
                $imageSrc = $mainURL . str_replace('\\', '/', $card["image_url"]);
                $imageHtml = "<img class='result-thumb' loading='lazy' src='" . $h($imageSrc) . "' alt=''>";
            }

            // Graded cards have a grade instead of a condition
            $condition = $card["condition"] ?? '';
            if ($condition === '' && !empty($card["grade"])) {
                $condition = "Grade " . $card["grade"];
            }

            $price = is_numeric($card["price"] ?? null) ? "$" . number_format((float)$card["price"], 2) : "";

            $rows .= "<tr class='search-item'
                    data-card-id='" . $h($card["card_id"]) . "'
                    data-name='" . $h($card["name"]) . "'
                    data-set-num='" . $h($card["set_num"]) . "'>
                    <td>$imageHtml</td>
                    <td class='result-name'><a href='cards.php?card_id=" . urlencode($card["card_id"]) . "'>" . $h($card["name"]) . "</a></td>
                    <td>" . $h($card["set"]) . "</td>
                    <td>" . $h($card["set_num"]) . "</td>
                    <td>" . $h($card["lang"]) . "</td>
                    <td>" . $h($condition) . "</td>
                    <td>" . $h($card["printing"]) . "</td>
                    <td>" . $h($price) . "</td>
                </tr>";
        }

        if ($rows === "") {
            echo "<p class='no-results'> There are no entries in stock.</p>";
            exit;
        }

        // Page buttons: Prev, 1 ... (current-2 .. current+2) ... last, Next
        $pager = "";
        if ($totalPages > 1) {
            $btn = function ($label, $target, $disabled = false, $current = false) {
                $class = 'page-btn' . ($current ? ' current' : '');
                return "<button type='button' class='$class' data-page='$target'"
                     . ($disabled ? " disabled" : "")
                     . ($current ? " aria-current='page'" : "")
                     . ">$label</button>";
            };

            $pager .= $btn("&laquo; Prev", $page - 1, $page <= 1);

            $last = 0;
            for ($i = 1; $i <= $totalPages; $i++) {
                if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2) {
                    if ($last && $i - $last > 1) {
                        $pager .= "<span class='page-gap'>&hellip;</span>";
                    }
                    $pager .= $btn($i, $i, false, $i === $page);
                    $last = $i;
                }
            }

            $pager .= $btn("Next &raquo;", $page + 1, $page >= $totalPages);
        }

        $first = ($page - 1) * 20 + 1;
        $lastShown = $first + count($cards) - 1;

        echo "<div class='table-container' data-total='$total'>
            <p class='result-count'>Showing $first&ndash;$lastShown of $total</p>
            <table id='results-table'>
                <thead>
                    <tr>
                        <th></th><th>Name</th><th>Set</th><th>No.</th>
                        <th>Language</th><th>Condition</th><th>Printing</th><th>Price</th>
                    </tr>
                </thead>
                <tbody>$rows</tbody>
            </table>
            <div class='pagination' style='text-align:center; margin:16px 0;'>$pager</div>
        </div>";
        exit;
    }
?>