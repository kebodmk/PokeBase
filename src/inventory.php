<?php
    require_once __DIR__ . "/includes/config.php";
    require_once __DIR__ . "/includes/PokeDatabase.php";
    include "includes/header.php";
    include "navigation.php";
    include "search.php";

    // Distinct sets and printings for the dropdowns 
    $options   = getJSONFromURL($mainURL . "/api/cards/search?options=1&in_inventory=1");
    $setList   = $options["sets"] ?? [];
    $printList = $options["printings"] ?? [];
?>
<script src="<?= asset('search.js') ?>" defer></script>
<script src="<?= asset('inventory.js') ?>" defer></script>
<div id="main">
    <div class="topnav" style="text-align:center">
        <h2>Search Cards in Inventory</h2>
        <?php if ($isManager or $isEmployee): ?>
        <div class="just-tcg-container" style="text-align:center">
            <button type="button" onclick="window.location.href='tcg.php'">Add a Card</button>
            <?php if ($isManager): ?>
            <button id="update-inventory" type="button" onclick="updateInventory()">
                Update Inventory
            </button>
            <p id="update-status"></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <br><br>

        <?php if ($isManager or $isEmployee): ?>
            <details id="scan-details">
                <summary>Scan a card</summary>
                <p>
                    Take a picture of the card to fill in its name and set number.
                    If only one card matches, it opens automatically. If the cards
                    that match have no picture yet, the photo you took is saved to
                    all of them first.
                </p>
                <?php include __DIR__ . "/scanner.php"; ?>
                <BR>
            </details>
        <?php endif; ?>

        <div class="topnav">
            <input type="text" id="search-bar" placeholder="Search..">
            <input type="text" id="set-num-search" placeholder="Set Number..">
        </div>

        <!-- FILTERS -->
        <select id="sets-select" class="Filters" style="flex: 1; min-width: 50px; text-align:center;">
            <option value="">Select a Set</option>
            <?php foreach ($setList as $set): $v = htmlspecialchars($set, ENT_QUOTES); ?>
                <option value="<?= $v ?>"><?= $v ?></option>
            <?php endforeach; ?>
        </select>

        <select id="prints-select" class="Filters" style="flex: 1; min-width: 50px; text-align:center;">
            <option value="">Select a Print</option>
            <?php foreach ($printList as $print): $v = htmlspecialchars($print, ENT_QUOTES); ?>
                <option value="<?= $v ?>"><?= $v ?></option>
            <?php endforeach; ?>
        </select>

        <div id="results"></div>
    </div>
</div>
<?php
    include "includes/footer.php";
?>