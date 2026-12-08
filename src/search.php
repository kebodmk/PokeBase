<?php
    require_once __DIR__ . "/includes/config.php";
    require_once __DIR__ . "/includes/functions.php";

    $cardDataURL = $mainURL."/api/cards/search?in_inventory=1";
    $cardResponse  = getJSONFromURL($cardDataURL);
    $cards = $cardResponse["cards"];

    // Grab what's in the search bar
    if (isset($_GET['query'])) {
        $search_string     = trim($_GET['query']);
        $search_set_string = trim($_GET['set_num'] ?? '');
        $selected_Set      = trim($_GET['set'] ?? '');
        $selected_Print    = trim($_GET['printing'] ?? '');

        $h = function ($value) {
            return htmlspecialchars((string)($value ?? ''), ENT_QUOTES);
        };

        $displayedCards = [];
        $rows = "";

        foreach ($cards as $card) {
            $matchesName   = $search_string === '' || stripos($card["name"], $search_string) !== false;
            $matchesSetNum = $search_set_string === '' || stripos($card["set_num"], $search_set_string) !== false;
            $matchesSet    = $selected_Set === ''   || strcasecmp($card["set"], $selected_Set) === 0;
            $matchesPrint  = $selected_Print === '' || strcasecmp($card["printing"], $selected_Print) === 0;

            // One entry per card/set/printing/condition combination
            $key = $card["name"] . '|' . $card["set_num"] . '|' . $card["set"] . '|' . $card["printing"] . '|' . $card["condition"];

            if (!($matchesName && $matchesSetNum && $matchesSet && $matchesPrint) || isset($displayedCards[$key])) {
                continue;
            }
            $displayedCards[$key] = true;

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
            echo "<p class='no-results'>No cards found.</p>";
        } else {
            echo "<div class='table-container'>
                <table id='results-table'>
                    <thead>
                        <tr>
                            <th></th><th>Name</th><th>Set</th><th>No.</th>
                            <th>Language</th><th>Condition</th><th>Printing</th><th>Price</th>
                        </tr>
                    </thead>
                    <tbody>$rows</tbody>
                </table>
            </div>";
        }
        exit;
    }
?>