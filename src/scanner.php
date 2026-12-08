<?php
/*
 * Camera scanner widget. This is a supporting file, not a page: include it from a page that
 * has already done its own requirePageRole() check and loaded the header, for example:
 *
 *     <?php include "scanner.php"; ?>
 *     <script>
 *         document.addEventListener("DOMContentLoaded", () => {
 *             initScanner({ nameField: "#name", setNumField: "#set_num" });
 *         });
 *     </script>
 *
 * Options for initScanner() are documented at the top of scanner.js.
 */

// Opening scanner.php directly in the browser does nothing
if (strcasecmp(basename($_SERVER['SCRIPT_FILENAME'] ?? ''), basename(__FILE__)) === 0) {
    http_response_code(404);
    exit;
}
?>
<?php if ($isManager or $isEmployee): ?>
    <div id="scanner">
        <p id="scanner-status"></p>

        <div id="scanner-frame">
            <video id="scanner-video" autoplay playsinline muted></video>
            <div class="scanner-guide"></div>
        </div>
        <canvas id="scanner-canvas" style="display:none;"></canvas>
        <img id="scanner-photo" alt="" style="display:none;">
        <button id="scanner-start" type="button" class="pictureButtons">
            <!-- Camera icon -->
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path>
                <circle cx="12" cy="13" r="3"></circle>
            </svg>
            <span>Activate Camera</span>
        </button>
        <button id="scanner-snap" type="button" class="pictureButtons" style="display:none">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path>
                <circle cx="12" cy="13" r="3"></circle>
            </svg>
            <span>Take Picture</span>
        </button>
        <button id="scanner-retake" type="button" class="pictureButtons" style="display:none">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path>
                <circle cx="12" cy="13" r="3"></circle>
            </svg>
            <span>Retake</span>
        </button>
    </div>

<script src="<?= asset('scanner.js') ?>" defer></script>
<?php endif ?>