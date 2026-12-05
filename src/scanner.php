<?php
    require_once __DIR__ . "/includes/auth_cookie.php";
    requirePageRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    include "includes/header.php";
    include "navigation.php"
?>
<div id = "main">
    <div id = "scanner">
        <div id = "scanner-camera">
            <video id = "scanner-video" autoplay playsinline muted></video>
        </div>
        <button type = "button" id = "scanner-capture" disabled>Capture</button>
        <p>Name: <output id = "scanner-name"></output></p>
        <p>Set Number: <output id = "scanner-set-number"></output></p>
        <p id = "scanner-status" role = "status"></p>
    </div>
</div>
<script src = "scanner.js" defer></script>
<?php
    include "includes/footer.php";
?>