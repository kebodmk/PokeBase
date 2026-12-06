/*
 * Reusable card scanner. scanner.php supplies the camera markup; a page includes it and then calls
 *
 *     initScanner({ nameField, setNumField, uploadImage, onCard, apiBase })
 *
 * Options (all optional):
 *   nameField    selector or element of the page's own "card name" input. The scan fills it in.
 *   setNumField  selector or element of the page's own "set number" input. The scan fills it in.
 *   uploadImage  true = also save the photo onto every card with that name and set number
 *                (api/cards/update-image). Needs the card to exist. Default false.
 *   read         false = photo only: take the picture and stop, without asking the model to read the
 *                card (for pages that already know which card it is). Default true.
 *   onPhoto      function({ blob }) called as soon as a picture is taken, before it is read, so the
 *                page can keep the photo even if the card turns out to be unreadable. May be async;
 *                if it returns a string, that string is shown as the status message.
 *   onCard       function({ name, set_num, blob }) called after the fields are filled, so the page
 *                can do its own thing (run a search, add the card to a trade, ...). May be async.
 *                If it returns a string, that string is shown as the status message.
 *   apiBase      where the API lives, relative to the page. Default "api".
 *
 * Run it from DOMContentLoaded: this file is loaded with `defer`, so it is ready by then.
 */
function initScanner(options = {}) {
    const {
        nameField: nameOption = null,
        setNumField: setNumOption = null,
        uploadImage: saveImage = false,
        read: readText = true,
        onPhoto = null,
        onCard = null,
        apiBase = "api",
    } = options;

    const startBtn  = document.getElementById("scanner-start");
    const snapBtn   = document.getElementById("scanner-snap");
    const retakeBtn = document.getElementById("scanner-retake");
    const video     = document.getElementById("scanner-video");
    const canvas    = document.getElementById("scanner-canvas");
    const photo     = document.getElementById("scanner-photo");
    const statusEl  = document.getElementById("scanner-status");
    const frame     = document.getElementById("scanner-frame");

    // A selector or element for a field on the page; without one the scanner still works, it just keeps no field
    const resolveField = f => (typeof f === "string" ? document.querySelector(f) : f) || { value: "" };
    const nameField    = resolveField(nameOption);
    const setNumField  = resolveField(setNumOption);

    const CARD_RATIO = 63 / 88;   // width / height

    let stream = null;

    // Retake support: which card the last scan was for, and whether the next picture is a retake
    let lastCardKey = "";
    let isRetake = false;

    // Values the scanner last wrote into the fields, so a stale one can be told apart from something the user typed
    const lastScanned = { name: "", set_num: "" };

    // Reads a response as JSON, with a readable error if the server sent HTML or a PHP warning instead
    async function parseJson(res) {
        const text = await res.text();
        try {
            return JSON.parse(text);
        } catch {
            console.error("Non-JSON response:", text);
            // Strip tags so a PHP error page reads as plain text in the status line
            const preview = text.replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim().slice(0, 250);
            throw new Error(`Server returned an unexpected response (status ${res.status}): ${preview}`);
        }
    }

    async function startCamera() {
        statusEl.textContent = "";
        try {
            // This line triggers the browser's permission prompt
            stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: "environment",
                    width:  { ideal: 1440 },
                    height: { ideal: 2016 },       // 5:7-ish portrait
                    aspectRatio: { ideal: CARD_RATIO }
                },
                audio: false
            });
            video.srcObject = stream;
            frame.style.display = "block";
            photo.style.display = "none";
            startBtn.style.display = "none";
            retakeBtn.style.display = "none";
            snapBtn.style.display = "inline-flex";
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

    function stopCamera() {
        if (stream) {
            stream.getTracks().forEach(track => track.stop());
            stream = null;
        }
        video.srcObject = null;
        frame.style.display = "none";
    }

    // Sends the picture to api/scanner, which reads the card's name and set number.
    // Resolves with { name, set_number } (either may be null if it couldn't be read).
    async function readCard(blob) {
        statusEl.textContent = "Reading card…";
        const res  = await fetch(`${apiBase}/scanner/index.php`, {
            method: "POST",
            body: blob,
            credentials: "same-origin"
        });
        const card = await parseJson(res);
        if (!res.ok) {
            throw new Error(card.message || "Could not read the card.");
        }
        return card;
    }

    // Puts the scan result into the fields. A value left over from the previous scan is
    // cleared first, so it can't be attached to a different card. Anything the user typed is kept.
    function applyScan(card = {}) {
        const results = { name: card.name, set_num: card.set_number };
        const fields  = { name: nameField, set_num: setNumField };

        for (const key of Object.keys(fields)) {
            const field  = fields[key];
            const before = field.value;

            if (field.value === lastScanned[key]) {
                field.value = "";
            }
            lastScanned[key] = results[key] || "";
            if (results[key]) {
                field.value = results[key];
            }

            // Setting .value doesn't fire "input", so tell the page's own listeners the field changed
            if (field.value !== before) {
                field.dispatchEvent?.(new Event("input", { bubbles: true }));
            }
        }
    }

    // Saves the photo onto the cards matching the name and set number (only used when uploadImage is on)
    async function uploadImage(blob) {
        // Keys match what the route reads: name, set_num (plus the image)
        const payload = {
            name:    nameField.value.trim(),
            set_num: setNumField.value.trim()
        };

        if (!payload.name || !payload.set_num) {
            statusEl.textContent = "Enter the card name and set number first.";
            return;
        }

        statusEl.textContent = "Uploading...";

        const form = new FormData();
        form.append("image", blob, "scan.jpg");
        for (const [key, value] of Object.entries(payload)) {
            form.append(key, value);   // adds "name" and "set_num"
        }

        // A retake of the same card replaces its existing photo instead of only filling empty cards
        const cardKey = `${payload.name.toLowerCase()}|${payload.set_num.toLowerCase()}`;
        if (isRetake && cardKey === lastCardKey) {
            form.append("replace", "1");
        }

        try {
            const res = await fetch(`${apiBase}/cards/update-image`, {
                method: "POST",
                body: form,
                credentials: "same-origin"
            });
            const data = await parseJson(res);
            if (!res.ok || !data.success) {
                throw new Error(data.message || "Upload failed");
            }
            lastCardKey = cardKey;   // a retake of this same card replaces its photo
            isRetake = false;
            if (data.updated === false) {
                statusEl.textContent = data.message;
            } else {
                statusEl.textContent = data.replaced
                    ? `Photo replaced on ${data.cards_updated} card(s).`
                    : `Image applied to all "${payload.name}" cards in set ${payload.set_num}.`;
            }
        } catch (err) {
            statusEl.textContent = "Error: " + err.message;
        }
    }

    async function takePicture() {
        const vw = video.videoWidth;
        const vh = video.videoHeight;
        if (!vw || !vh) {
            statusEl.textContent = "The camera isn't ready yet. Try again in a moment.";
            return;
        }

        // Find the largest centered card-shaped region inside the video frame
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
            cropX, cropY, cropW, cropH,       // source region
            0, 0, canvas.width, canvas.height // destination
        );

        photo.src = canvas.toDataURL("image/jpeg", 0.9);
        photo.style.display = "block";

        stopCamera();
        snapBtn.style.display = "none";
        retakeBtn.style.display = "inline-flex";
        retakeBtn.disabled = true;           // don't restart the camera while the scan is running

        try {
            const blob = await new Promise(resolve => canvas.toBlob(resolve, "image/jpeg", 0.9));
            if (!blob) {
                throw new Error("Could not create the image.");
            }

            if (onPhoto) {
                const photoNote = await onPhoto({ blob });
                if (typeof photoNote === "string") {
                    statusEl.textContent = photoNote;
                }
            }

            if (!readText) {
                return;   // photo only: nothing to read
            }

            // 1. Read the name and set number off the card
            let readError = "";
            try {
                applyScan(await readCard(blob));
            } catch (err) {
                readError = err.message;
                applyScan({});               // still clears values left over from the last scan
            }

            // 2. Nothing readable at all
            const name   = nameField.value.trim();
            const setNum = setNumField.value.trim();
            if (!name && !setNum) {
                statusEl.textContent = (readError || "Couldn't read the card.")
                    + " Retake the picture, or enter the details by hand first.";
                return;
            }

            statusEl.textContent = "Scanned: " + [name, setNum].filter(Boolean).join(" · ");

            // 3. Let the page use the result (fill its form, run a search, add to a trade, ...)
            if (onCard) {
                const note = await onCard({ name, set_num: setNum, blob });
                if (typeof note === "string") {
                    statusEl.textContent = note;
                }
            }

            // 4. Optionally save the photo onto the matching cards
            if (saveImage) {
                await uploadImage(blob);
            }
        } catch (err) {
            statusEl.textContent = "Error: " + err.message;
        } finally {
            retakeBtn.disabled = false;
        }
    }

    startBtn.addEventListener("click", startCamera);
    snapBtn.addEventListener("click", takePicture);
    retakeBtn.addEventListener("click", () => {
        isRetake = true;
        startCamera();
    });
    window.addEventListener("beforeunload", stopCamera);

    return {
        startCamera,
        stopCamera,
        setStatus: text => { statusEl.textContent = text; }   // for pages that report progress from onCard
    };
}