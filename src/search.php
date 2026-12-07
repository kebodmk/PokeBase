<?php
    require_once __DIR__ . "/includes/config.php";
    include "includes/functions.php";

    $cardDataURL = $mainURL."/api/cards/search?in_inventory=1";
    $cardResponse  = getJSONFromURL($cardDataURL);
    $cards = $cardResponse["cards"];

    //Grab whats in search bar
    if (isset($_GET['query'])) {
        $search_string  = trim($_GET['query']);
        $search_set_string = trim($_GET['set_num'] ?? '');
        $selected_Set   = trim($_GET['set'] ?? '');
        $selected_Print = trim($_GET['printing'] ?? '');

        {
            $displayedCards = [];

            foreach ($cards as $card) {
                $matchesName   = $search_string === '' || stripos($card["name"], $search_string) !== false;
                $matchesSetNum = $search_set_string === '' || stripos($card["set_num"], $search_set_string) !== false;
                $matchesSet    = $selected_Set === ''   || strcasecmp($card["set"], $selected_Set) === 0;
                $matchesPrint  = $selected_Print === '' || strcasecmp($card["printing"], $selected_Print) === 0;

                // One entry per card/set/printing combination, so the same card
                // in a different printing isn't hidden by the duplicate check.
                $key = $card["name"] . '|' . $card["set_num"] . '|' . $card["set"] . '|' . $card["printing"] . $card["condition"];

                if ($matchesName && $matchesSetNum && $matchesSet && $matchesPrint && !isset($displayedCards[$key])) {
                    echo "<div class='search-item'
                        data-card-id='" . htmlspecialchars($card["card_id"], ENT_QUOTES) . "'
                        data-name='" . htmlspecialchars($card["name"], ENT_QUOTES) . "'
                        data-set-num='" . htmlspecialchars($card["set_num"], ENT_QUOTES) . "'>
                        <a href='cards.php?card_id=" . urlencode($card["card_id"]) . "'>" .
                        htmlspecialchars($card['name']) . " || " .
                        htmlspecialchars($card['set']) . " " .
                        htmlspecialchars($card['set_num']) . " || ".
                        htmlspecialchars($card['lang']) . " || " .
                        htmlspecialchars($card['condition']) . " || " .
                        htmlspecialchars($card['printing']) . " || $" .
                        htmlspecialchars($card['price']) .
                        "</a>
                    </div>";
                    $displayedCards[$key] = true;
                }
            }
        }
        exit;
    }
?>