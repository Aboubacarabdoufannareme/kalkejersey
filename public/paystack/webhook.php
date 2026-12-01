<?php

// Paystack webhook endpoint. Paystack POSTs charge events here.
//
// Security model:
//  - the HMAC-SHA512 signature is validated against the EXACT raw
//    request body before any JSON parsing (Paystack::validWebhookSignature)
//  - the payload is never trusted as proof of payment — settlement
//    re-verifies every transaction server-to-server
//  - event deduplication uses kj_paystack_events.dedupe_key
//
// Responses: 200 for handled/duplicate/ignored events, 400 for
// malformed input, 401 for bad signatures, 500 when processing must
// be retried (Paystack redelivers on non-2xx).

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/services/Paystack.php';
require_once __DIR__ . '/../../app/models/PaystackSettlement.php';
require_once __DIR__ . '/../../app/models/PaystackWebhook.php';

no_store_headers();

header('Content-Type: text/plain; charset=utf-8');

// Read the raw body BEFORE anything else — signature validation must
// see the exact bytes Paystack sent.
$rawBody = file_get_contents('php://input');
if ($rawBody === false || $rawBody === '') {
    http_response_code(400);
    echo 'empty_body';
    exit;
}

$signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? null;

try {
    $paystack = new Paystack();
} catch (Throwable $e) {
    // Misconfiguration is not the caller's fault — ask for a retry
    // rather than rejecting the event permanently.
    http_response_code(500);
    echo 'not_configured';
    exit;
}

if (!$paystack->validWebhookSignature($rawBody, is_string($signature) ? $signature : null)) {
    http_response_code(401);
    echo 'invalid_signature';
    exit;
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo 'malformed_json';
    exit;
}

$database = new Database();
$connection = $database->connect();

$settlement = new PaystackSettlement($connection, $paystack);
$handler = new PaystackWebhook($connection, $settlement);

// Deterministic dedupe key: hash of the exact raw payload. An
// identical redelivery hashes identically; distinct events differ.
$dedupeKey = 'wh_' . hash('sha256', $rawBody);

[$http, $result] = $handler->handleEvent($payload, $dedupeKey, $rawBody);

http_response_code($http);
echo $result;
exit;
