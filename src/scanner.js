// Scanner page: sends a photo from the camera to api/scanner/, which reads the card's name and set number

const CARD_RATIO = 63 / 88; // width / height, same as #scanner-video in styles.css

const video = document.getElementById('scanner-video');
const captureButton = document.getElementById('scanner-capture');
const nameField = document.getElementById('scanner-name');
const setNumberField = document.getElementById('scanner-set-number');
const statusLine = document.getElementById('scanner-status');

async function startCamera() {
    try {
        video.srcObject = await navigator.mediaDevices.getUserMedia({
            video: {
                facingMode: 'environment',
                width: { ideal: 1920 },
                height: { ideal: 1080 },
                advanced: [{ focusMode: 'continuous' }],
            },
        });
    } catch {
        statusLine.textContent = 'Could not start the camera. Allow camera access, and open this page over HTTPS.';
    }
}

// The part of the camera's picture shown on screen, at full resolution
function takePhoto() {
    const canvas = document.createElement('canvas');
    canvas.width = Math.min(video.videoWidth, video.videoHeight * CARD_RATIO);
    canvas.height = canvas.width / CARD_RATIO;
    const x = Math.round((canvas.width - video.videoWidth) / 2);
    const y = Math.round((canvas.height - video.videoHeight) / 2);
    canvas.getContext('2d').drawImage(video, x, y);
    return new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.95));
}

video.addEventListener('loadedmetadata', () => { captureButton.disabled = false; });

captureButton.addEventListener('click', async () => {
    captureButton.disabled = true;
    nameField.textContent = '';
    setNumberField.textContent = '';
    statusLine.textContent = 'Reading card…';
    try {
        const response = await fetch('api/scanner/index.php', { method: 'POST', body: await takePhoto() });
        const card = await response.json();
        if (!response.ok) {
            throw new Error(card.message);
        }
        nameField.textContent = card.name ?? 'Not found';
        setNumberField.textContent = card.set_number ?? 'Not found';
        statusLine.textContent = '';
    } catch (error) {
        statusLine.textContent = error.message;
    }
    captureButton.disabled = false;
});

startCamera();
