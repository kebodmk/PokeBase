<?php

header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/PokeDatabase.php';
require_once __DIR__ . '/../../includes/json_functions.php';
require_once __DIR__ . '/../api_functions.php';

/*
------------------------------------------------------------
POST /api/scanner/index.php
Body: a JPEG photo of a card
Returns the name and set_number that the OCR server (ocr_server/) reads from it, null if not found
------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
}

requireRole([ROLE_MANAGER, ROLE_EMPLOYEE]);

// config.php sets these when the OCR server isn't on this computer
$curl = curl_init(($ocrServerUrl ?? 'http://127.0.0.1:8765') . '/read');
curl_setopt_array($curl, [
    CURLOPT_POSTFIELDS => file_get_contents('php://input'),
    CURLOPT_HTTPHEADER => ['Content-Type: image/jpeg', 'X-API-Key: ' . ($ocrServerKey ?? '')],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 60,
]);
$response = curl_exec($curl);
$status = curl_getinfo($curl, CURLINFO_HTTP_CODE);

if ($status !== 200) {
    error_log("OCR server HTTP $status: " . curl_error($curl) . $response);
    sendJson(502, ['success' => false, 'message' => 'The card could not be read. Is the OCR server running?']);
}

echo $response;
