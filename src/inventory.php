<?php
require_once __DIR__ . "/includes/config.php";
include "includes/header.php";
include "navigation.php";
include "search.php";

require_once __DIR__ . "/includes/PokeDatabase.php";
?>
<script src="search.js" defer></script>
<div id="main">
    <div class="topnav" style="text-align:center">
        <h2>Search Cards in Inventory</h2>
        <div class="just-tcg-container" style="text-align:center">
            <button onclick="window.location.href='tcg.php'">Add a Card</button>
            <button id="update-inventory" type="button" onclick="updateInventory()">
                Update Inventory
            </button>

            <p id="update-status"></p>
        </div>
        <BR><BR>
        <div class="just-tcg-container" style="text-align:center">
            <button onclick="window.location.href='tcg.php'">Add a Card</button>
            <button id="update-inventory" type="button" onclick="updateInventory()">
                Update Inventory
            </button>

            <p id="update-status"></p>
        </div>
        <BR><BR>
        <div class="topnav">
            <input type="text" id="search-bar" placeholder="Search..">
        </div>

        <!-- FILTERS -->
        <select id="sets-select" class="Filters" style="flex: 1; min-width: 50px; text-align:center;">
            <option value="">Select a Set</option>
            <?php
            if ($cards) {
                $displayedSets = [];
                foreach ($cards as $card) {
                    if (!isset($displayedSets[$card["set"]])) {
                        $displayedSets[$card["set"]] = true;
                        $setValue = htmlspecialchars($card['set']);
                        echo "<option value=\"{$setValue}\">{$setValue}</option>";
                    }
                }
            }
            ?>
        </select>

        <select id="prints-select" class="Filters" style="flex: 1; min-width: 50px; text-align:center;">
            <option value="">Select a Print</option>
            <?php
            if ($cards) {
                $displayedPrints = [];
                foreach ($cards as $card) {
                    if (!isset($displayedPrints[$card["printing"]])) {
                        $displayedPrints[$card["printing"]] = true;
                        $printValue = htmlspecialchars($card['printing']);
                        echo "<option value=\"{$printValue}\">{$printValue}</option>";
                    }
                }
            }
            ?>
        </select>

        <div id="results"></div>
    </div>
</div>
<?php
include "includes/footer.php";
?>
<script>
    async function updateInventory() {
        const button = document.getElementById("update-inventory");
        const status = document.getElementById("update-status");

        button.disabled = true;
        button.textContent = "Updating...";
        status.textContent = "Updating inventory prices...";

        try {
            const response = await fetch("api/just_tcg/index.php?route=update_inventory", {
                method: "POST",
                credentials: "same-origin"
            });

            const rawResponse = await response.text();

            console.log("HTTP Status:", response.status);
            console.log("Raw Response:", rawResponse);

            const data = JSON.parse(rawResponse);

            console.log("Parsed Data:", data);

            if (!response.ok || !data.success) {
                throw new Error(data.error || "Update failed");
            }

            status.textContent =
                `Updated ${data.updated} of ${data.total_cards} unique variants ` +
                `using ${data.requests} API requests. ` +
                `${data.skipped} skipped.`;

            setTimeout(() => {
                window.location.reload();
            }, 2000);

        } catch (error) {
            status.textContent = error.message;
        } finally {
            button.disabled = false;
            button.textContent = "Update Inventory";
        }
    }
</script>