<?php
    require_once __DIR__ . "/includes/auth_cookie.php";
    requirePageRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

    include "includes/header.php";
    include "navigation.php";
?>
<div id="main" style="text-align:center">
    <h2>Scanner</h2>

    <input type="text" id="name" name="name" placeholder="Card name" required>
    <input type="text" id="set_num" name="set_num" placeholder="Set number" required>

    <button id="startBtn" class = "pictureButtons">
        <svg xmlns="http://w3.org" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path>
            <circle cx="12" cy="13" r="3"></circle>
        </svg>
        <span>Activate Camera</span>
    </button>
    <button id="snapBtn" class = "pictureButtons" style="display:none">
        <svg xmlns="http://w3.org" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path>
            <circle cx="12" cy="13" r="3"></circle>
        </svg>
        <span>Take Picture</span>
    </button>
    <button id="retakeBtn" class = "pictureButtons" style="display:none"><svg xmlns="http://w3.org" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path>
            <circle cx="12" cy="13" r="3"></circle>
        </svg>
        <span>Retake</span>
    </button>

    <p id="status"></p>

    <div id="cameraFrame">
        <div style="position:absolute; inset:8%; border:2px dashed rgba(255,255,255,.8); border-radius:8px; pointer-events:none;">
            <video id="video" autoplay playsinline></video>
        </div>
    </div>
    <canvas id="canvas" style="display:none;"></canvas>
    <img id="photo" alt="Captured photo" style="display:none; max-width:100%;">
</div>

<script>
    const startBtn  = document.getElementById("startBtn");
    const snapBtn   = document.getElementById("snapBtn");
    const retakeBtn = document.getElementById("retakeBtn");
    const video     = document.getElementById("video");
    const canvas    = document.getElementById("canvas");
    const photo     = document.getElementById("photo");
    const statusEl  = document.getElementById("status");
    const frame = document.getElementById("cameraFrame");

    let stream = null;

    async function startCamera() {
        statusEl.textContent = "";
        try {
            // This line triggers the browser's permission prompt
            stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: "environment",
                    width:  { ideal: 1440 },
                    height: { ideal: 2016 },       // 5:7
                    aspectRatio: { ideal: 5 / 7 }
                },
                audio: false
            });
            video.srcObject = stream;
            frame.style.display = "block";
            photo.style.display = "none";
            startBtn.style.display = "none";
            retakeBtn.style.display = "none";
            snapBtn.style.display = "inline-block";
        } catch (err) {
            if (err.name === "NotAllowedError") {
                statusEl.textContent = "Camera permission was denied.";
            } else if (err.name === "NotFoundError") {
                statusEl.textContent = "No camera found on this device.";
            } else {
                statusEl.textContent = "Could not start camera: " + err.message;
            }
        }
    }

    async function uploadImage(blob) {
        // Keys match what the route reads: name, set_number (plus the image)
        const payload = {
            name:       document.getElementById("name").value.trim(),
            set_num: document.getElementById("set_num").value.trim()
        };

        if (!payload.name || !payload.set_num) {
            statusEl.textContent = "Enter the card name and set number first.";
            return;
        }

        statusEl.textContent = "Uploading...";

        const form = new FormData();
        form.append("image", blob, "scan.jpg");
        for (const [key, value] of Object.entries(payload)) {
            form.append(key, value);   // adds "name" and "set_number"
        }

        try {
            const res = await fetch("api/cards/update-image", {
                method: "POST",
                body: form,
                credentials: "same-origin"
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || "Upload failed");
            }
            statusEl.textContent = `Image applied to all "${payload.name}" cards in set ${payload.set_num}.`;
        } catch (err) {
            statusEl.textContent = "Error: " + err.message;
        }
    }

    async function priceImage(blob) {
        // Get price off of image
        
    }

    function stopCamera() {
        if (stream) {
            stream.getTracks().forEach(track => track.stop());
            stream = null;
        }
        frame.style.display = "none";
    }

    const CARD_RATIO = 5 / 7;   // width / height

function takePicture(/*purpose*/) {
    const vw = video.videoWidth;
    const vh = video.videoHeight;

    // Find the largest centered 5:7 region inside the video frame
    let cropW, cropH;
    if (vw / vh > CARD_RATIO) {          // video is wider than a card
        cropH = vh;
        cropW = vh * CARD_RATIO;
    } else {                             // video is taller than a card
        cropW = vw;
        cropH = vw / CARD_RATIO;
    }
    const cropX = (vw - cropW) / 2;
    const cropY = (vh - cropH) / 2;

    canvas.width  = Math.round(cropW);
    canvas.height = Math.round(cropH);
    canvas.getContext("2d").drawImage(
        video,
        cropX, cropY, cropW, cropH,      // source region
        0, 0, canvas.width, canvas.height // destination
    );

    photo.src = canvas.toDataURL("image/jpeg", 0.9);
    photo.style.display = "block";

    stopCamera();
    snapBtn.style.display = "none";
    retakeBtn.style.display = "inline-block";
    //if (purpose === "upload") {
        canvas.toBlob(uploadImage, "image/jpeg", 0.9);
    //}
    /**
     * else if (purpose === "pricing") {
     *     canvas.toBlob(priceImage, "image/jpeg", 0.9);
     * }
     * 
     * else if (purpose === "add") {
     *     canvas.toBlob(addInfo, "image/jpeg", 0.9);
     * }
     */
}

    startBtn.addEventListener("click", startCamera);
    snapBtn.addEventListener("click", /**() => */takePicture/*( "upload")*/);
    retakeBtn.addEventListener("click", startCamera);
    window.addEventListener("beforeunload", stopCamera);
</script>
<?php
    include "includes/footer.php";
?>