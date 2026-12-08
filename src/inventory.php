<?php
    require_once __DIR__ . "/includes/config.php";
    require_once __DIR__ . "/includes/PokeDatabase.php";
    include "includes/header.php";
    include "navigation.php";
    include "search.php";

    // Distinct sets and printings for the dropdowns (the page only loads 20 cards at a time,
    // so these can't be built from the search results)
    $options   = getJSONFromURL($mainURL . "/api/cards/search?options=1&in_inventory=1");
    $setList   = $options["sets"] ?? [];
    $printList = $options["printings"] ?? [];
?>
<script src="<?= asset('search.js') ?>" defer></script>
<div id="main">
    <div class="topnav" style="text-align:center">
        <h2>Search Cards in Inventory</h2>
        <?php if ($isManager): ?>
        <div class="just-tcg-container" style="text-align:center">
            <button type="button" onclick="window.location.href='tcg.php'">Add a Card</button>
            <button id="update-inventory" type="button" onclick="updateInventory()">
                Update Inventory
            </button>
            <p id="update-status"></p>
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
<script>
    // Saves the scanned photo onto every card with this name and set number that has no picture yet
    // (not just the ones in inventory). Resolves to { error, saved }: error is "" when all is well
    // (or when this user can't save photos), saved is how many cards now use the new photo.
    async function addPhotoToMatchingCards(name, setNum, photo) {
        const readJson = async res => {
            const text = await res.text();
            try {
                return JSON.parse(text);
            } catch {
                throw new Error("the server sent an unexpected response (status " + res.status + ").");
            }
        };

        try {
            // Look at every card in the table with this name and set number. The upload matches on
            // them exactly, so the values come from the database, not from the scan.
            // per_page=100 because the search endpoint now returns 20 cards per page by default.
            const lookup = await fetch(
                "api/cards/search?name=" + encodeURIComponent(name)
                    + "&set_num=" + encodeURIComponent(setNum)
                    + "&per_page=100",
                { credentials: "same-origin" }
            );
            const found = await readJson(lookup);
            const same = (found.cards ?? []).filter(
                card => card.name === name && card.set_num === setNum
            );

            if (same.length === 0) {
                return { error: "the card's details couldn't be loaded.", saved: 0 };
            }

            if (same.every(card => card.image_url)) {
                return { error: "", saved: 0 };   // they all have a picture already
            }

            const form = new FormData();
            form.append("image", photo, "scan.jpg");
            form.append("name", name);
            form.append("set_num", setNum);

            const res = await fetch("api/cards/update-image", {
                method: "POST",
                body: form,
                credentials: "same-origin"
            });

            if (res.status === 401 || res.status === 403) {
                return { error: "", saved: 0 };   // only staff can save photos; everyone else just gets the card
            }

            const data = await readJson(res);
            if (!res.ok || !data.success) {
                return { error: data.message || "the upload failed.", saved: 0 };
            }

            return { error: "", saved: data.updated === false ? 0 : data.cards_updated };
        } catch (error) {
            console.error(error);
            return { error: error.message, saved: 0 };
        }
    }
    <?php if ($isManager): ?>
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
    <?php endif; ?>

    document.addEventListener("DOMContentLoaded", () => {
        const scanDetails = document.getElementById("scan-details");
        if (!scanDetails || typeof initScanner !== "function") {
            return;
        }

        const scanner = initScanner({
            nameField: "#search-bar",
            setNumField: "#set-num-search",

            // Runs after the scan has filled the name and set number
            onCard: async ({ blob }) => {
                // A scan means "find this card", so don't let an old filter hide it
                document.getElementById("sets-select").value = "";
                document.getElementById("prints-select").value = "";

                const showing = await searchNow();
                if (!showing) {
                    return;   // a newer search replaced this one
                }

                const items = [...document.querySelectorAll("#results .search-item")];

                if (items.length === 0) {
                    return "No card in inventory matches that. Retake the picture, or edit the fields.";
                }

                // Total matches across all pages (the results table reports it)
                const total = parseInt(
                    document.querySelector("#results [data-total]")?.dataset.total ?? items.length, 10
                );

                // Are all the results the same card? Then the photo belongs on all of them.
                const identities = new Set(
                    items.map(item => JSON.stringify([item.dataset.name, item.dataset.setNum]))
                );
                const sameCard = total === items.length && identities.size === 1;

                let saved = 0;
                if (sameCard) {
                    scanner.setStatus?.("Checking the card's picture…");   // needs the current scanner.js
                    const result = await addPhotoToMatchingCards(
                        items[0].dataset.name,
                        items[0].dataset.setNum,
                        blob
                    );

                    if (result.error) {
                        // Stay on this page so the message can be read; the cards are still listed
                        return "Found the card, but its picture wasn't saved: " + result.error;
                    }
                    saved = result.saved;
                }

                if (items.length === 1 && total === 1) {
                    window.location.href = items[0].querySelector("a").href;
                    return "One match found. Opening it…";
                }

                scanDetails.open = false;   // make room for the results

                return total + (sameCard ? " matches (the same card). " : " matches. ")
                    + (saved > 0 ? "Photo saved to " + saved + " card(s). " : "")
                    + "Pick one below.";
            }
        });
    });
</script>
<?php
    include "includes/footer.php";
?>