# OCR server

Reads a card's name and set number from a photo, for the scanner page.

## Run it locally

Run from this folder `ocr_server/` with python 3: 

```bat
python -m venv .venv
.venv\Scripts\pip install -r requirements.txt
```

Start the server:

```bat
.venv\Scripts\uvicorn server:app --port 8765
```

## Host it

Run the Dockerfile on the cloud host machine. Set an `API_KEY` environment variable in the host environment, then add to value `src/includes/config.php`:

```php
$ocrServerUrl = 'https://your-server-address';
$ocrServerKey = 'THE-API-KEY';
```
