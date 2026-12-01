<?php

// Paystack API client. Phase 1 scope: configuration loading,
// transaction initialization, transaction verification and webhook
// signature validation. This class performs NO database writes and
// never marks orders or payments as paid — settlement is a later phase.
//
// Credentials are loaded from config/paystack_cred.php (gitignored,
// outside the web root's public/ directory). The secret key is never
// printed, logged, returned or embedded in exceptions.
//
// HTTP transport is injectable so tests can mock responses without
// touching the network. The default transport is cURL with connect
// and total timeouts.

class PaystackException extends RuntimeException
{
}

class Paystack
{
    private const API_BASE = 'https://api.paystack.co';
    private const CONNECT_TIMEOUT = 5;
    private const TOTAL_TIMEOUT = 15;

    // Channels enabled for Ghana: card + mobile money. USSD is not
    // enabled for this store.
    public const DEFAULT_CHANNELS = ['card', 'mobile_money'];

    private const CURRENCY = 'GHS';

    private string $secretKey;
    private string $publicKey;
    private $transport;

    // $transport signature:
    //   function (string $method, string $url, array $headers, ?string $body)
    //       : array{http_code:int, body:string}
    // It may throw PaystackException (or any Throwable) on connection
    // failure. Tests inject a mock; production uses cURL.
    public function __construct(?callable $transport = null, ?array $config = null)
    {
        [$secret, $public] = self::loadCredentials($config);
        $this->secretKey = $secret;
        $this->publicKey = $public;
        $this->transport = $transport ?? [$this, 'curlTransport'];
    }

    public function publicKey(): string
    {
        return $this->publicKey;
    }

    // ---------- configuration ----------

    // Load keys from config/paystack_cred.php unless a $config array
    // with 'secret_key'/'public_key' is supplied (used by tests).
    // During this development phase only TEST keys are accepted.
    private static function loadCredentials(?array $config): array
    {
        if ($config === null) {
            if (!defined('PAYSTACK_SECRET_KEY') || !defined('PAYSTACK_PUBLIC_KEY')) {
                $credFile = dirname(__DIR__, 2) . '/config/paystack_cred.php';
                if (!is_file($credFile)) {
                    throw new PaystackException(
                        'Paystack credentials file is missing.'
                    );
                }
                require_once $credFile;
            }
            $secret = defined('PAYSTACK_SECRET_KEY') ? PAYSTACK_SECRET_KEY : '';
            $public = defined('PAYSTACK_PUBLIC_KEY') ? PAYSTACK_PUBLIC_KEY : '';
        } else {
            $secret = (string) ($config['secret_key'] ?? '');
            $public = (string) ($config['public_key'] ?? '');
        }

        if ($secret === '' || $public === '') {
            throw new PaystackException('Paystack credentials are not configured.');
        }

        // Secret and public keys have distinct prefixes — a swapped or
        // malformed pair is rejected before any API call is made.
        if (!str_starts_with($secret, 'sk_test_')) {
            throw new PaystackException(
                'Only Paystack test secret keys are accepted in this phase.'
            );
        }
        if (!str_starts_with($public, 'pk_test_')) {
            throw new PaystackException(
                'Only Paystack test public keys are accepted in this phase.'
            );
        }

        return [$secret, $public];
    }

    // Trusted callback URL. Resolution order:
    //   1. PAYSTACK_CALLBACK_URL environment variable (server override)
    //   2. PAYSTACK_CALLBACK_URL constant (config/paystack.php or
    //      server-level config)
    //   3. APP_BASE_URL env var + fixed callback path
    // Never derived from request input (Host header, query params).
    public static function callbackUrl(): string
    {
        $env = getenv('PAYSTACK_CALLBACK_URL');
        if ($env !== false && $env !== '') {
            return $env;
        }
        if (!defined('PAYSTACK_CALLBACK_URL')) {
            $cfg = dirname(__DIR__, 2) . '/config/paystack.php';
            if (is_file($cfg)) {
                require_once $cfg;
            }
        }
        if (defined('PAYSTACK_CALLBACK_URL') && PAYSTACK_CALLBACK_URL !== '') {
            return (string) PAYSTACK_CALLBACK_URL;
        }
        $base = getenv('APP_BASE_URL');
        if ($base !== false && $base !== '') {
            return rtrim($base, '/') . '/paystack/callback.php';
        }
        throw new PaystackException(
            'Paystack callback URL is not configured.'
        );
    }

    // ---------- helpers ----------

    // Convert a GHS decimal amount (string or float, max 2 decimals)
    // to integer pesewas. Rejects negatives, more than 2 decimals and
    // non-numeric input. This is the ONLY supported unit for the API.
    public static function toPesewas($amount): int
    {
        if (is_int($amount)) {
            $normalized = (string) $amount . '.00';
        } elseif (is_float($amount)) {
            $normalized = number_format($amount, 2, '.', '');
        } else {
            $normalized = trim((string) $amount);
        }

        if (!preg_match('/^\d+(\.\d{1,2})?$/', $normalized)) {
            throw new PaystackException('Amount must be a non-negative GHS value.');
        }

        $pesewas = (int) round(((float) $normalized) * 100);
        if ($pesewas <= 0) {
            throw new PaystackException('Amount must be greater than zero.');
        }

        return $pesewas;
    }

    // ---------- transaction initialize ----------

    // Initialize a Paystack transaction (hosted checkout).
    //
    // $params:
    //   email        string  — validated customer email
    //   amount       int     — amount in PESEWAS (use toPesewas())
    //   reference    string  — unique merchant reference (1-100 chars)
    //   callback_url string  — optional; defaults to callbackUrl()
    //   channels     array   — optional; defaults to card + mobile_money
    //   metadata     array   — optional; e.g. order_id / payment_id
    //   currency     string  — optional; only 'GHS' is accepted
    //
    // Returns ['success'=>bool, 'message'=>string,
    //          'data'=>['authorization_url','access_code','reference']]
    // Amounts are NEVER accepted in cedis here and never taken from
    // the browser — callers must pass pesewas derived server-side.
    public function initializeTransaction(array $params): array
    {
        $email = trim((string) ($params['email'] ?? ''));
        if ($email === '' || mb_strlen($email) > 150
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->failure('A valid customer email is required.');
        }

        $amount = $params['amount'] ?? null;
        if (!is_int($amount) || $amount <= 0) {
            return $this->failure('Amount must be a positive integer in pesewas.');
        }

        $reference = trim((string) ($params['reference'] ?? ''));
        if ($reference === '' || mb_strlen($reference) > 100
            || preg_match('/[\x00-\x1F\x7F]/', $reference)) {
            return $this->failure('A valid unique reference is required.');
        }

        $currency = strtoupper(trim((string) ($params['currency'] ?? self::CURRENCY)));
        if ($currency !== self::CURRENCY) {
            return $this->failure('Only GHS transactions are supported.');
        }

        try {
            $callbackUrl = isset($params['callback_url'])
                ? (string) $params['callback_url']
                : self::callbackUrl();
        } catch (PaystackException $e) {
            return $this->failure('Payment is not configured.');
        }

        $channels = $params['channels'] ?? self::DEFAULT_CHANNELS;
        if (!is_array($channels) || empty($channels)) {
            return $this->failure('At least one payment channel is required.');
        }

        $payload = [
            'email' => $email,
            'amount' => $amount,
            'currency' => self::CURRENCY,
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'channels' => array_values($channels),
        ];

        $metadata = $params['metadata'] ?? null;
        if (is_array($metadata) && !empty($metadata)) {
            $payload['metadata'] = $metadata;
        }

        $response = $this->request('POST', '/transaction/initialize', $payload);
        if (!$response['success']) {
            return $response;
        }

        $data = $response['data'];
        $authorizationUrl = (string) ($data['authorization_url'] ?? '');
        $accessCode = (string) ($data['access_code'] ?? '');

        if ($authorizationUrl === '' || $accessCode === '') {
            return $this->failure('Paystack returned an incomplete response.');
        }

        // Return only what callers need — never the raw payload.
        return [
            'success' => true,
            'message' => 'Transaction initialized.',
            'data' => [
                'authorization_url' => $authorizationUrl,
                'access_code' => $accessCode,
                'reference' => $reference,
            ],
        ];
    }

    // ---------- transaction verify ----------

    // Server-to-server verification. Returns normalized transaction
    // data for the future settlement layer:
    //   status, reference, amount (pesewas int), currency, email,
    //   channel, provider_reference (Paystack transaction id),
    //   paid_at, gateway_response, metadata.
    // This method NEVER mutates orders or payments.
    public function verifyTransaction(string $reference): array
    {
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 100
            || preg_match('/[\x00-\x1F\x7F]/', $reference)) {
            return $this->failure('A valid reference is required.');
        }

        $response = $this->request(
            'GET',
            '/transaction/verify/' . rawurlencode($reference)
        );
        if (!$response['success']) {
            return $response;
        }

        $data = $response['data'];

        $amount = $data['amount'] ?? null;
        if (!is_int($amount) && !(is_string($amount) && ctype_digit($amount))) {
            return $this->failure('Paystack returned an incomplete response.');
        }
        $amount = (int) $amount;

        $metadata = $data['metadata'] ?? null;

        return [
            'success' => true,
            'message' => 'Transaction verified.',
            'data' => [
                'status' => (string) ($data['status'] ?? ''),
                'reference' => (string) ($data['reference'] ?? $reference),
                'amount' => $amount,
                'currency' => strtoupper((string) ($data['currency'] ?? '')),
                'email' => (string) ($data['customer']['email'] ?? ''),
                'channel' => (string) ($data['channel'] ?? ''),
                'provider_reference' => isset($data['id'])
                    ? (string) $data['id']
                    : null,
                'paid_at' => isset($data['paid_at'])
                    ? (string) $data['paid_at']
                    : null,
                'gateway_response' => (string) ($data['gateway_response'] ?? ''),
                'metadata' => is_array($metadata) ? $metadata : [],
            ],
        ];
    }

    // ---------- webhook signature ----------

    // Validate the x-paystack-signature header against the RAW request
    // body. The body must be passed exactly as received — never parse,
    // re-encode or modify it before this call. Missing or malformed
    // signatures are rejected.
    public function validWebhookSignature(string $rawBody, ?string $signature): bool
    {
        if ($signature === null || $signature === '' || $rawBody === '') {
            return false;
        }
        if (!preg_match('/^[a-f0-9]{128}$/i', $signature)) {
            return false;
        }

        $expected = hash_hmac('sha512', $rawBody, $this->secretKey);

        return hash_equals($expected, strtolower($signature));
    }

    // ---------- HTTP layer ----------

    private function request(string $method, string $path, ?array $payload = null): array
    {
        $url = self::API_BASE . $path;
        $headers = [
            'Authorization: Bearer ' . $this->secretKey,
            'Content-Type: application/json',
        ];
        $body = $payload === null ? null : json_encode($payload);

        try {
            $response = ($this->transport)($method, $url, $headers, $body);
        } catch (PaystackException $e) {
            return $this->failure('Could not reach Paystack. Please try again.');
        } catch (Throwable $e) {
            error_log('Paystack transport error: ' . get_class($e));
            return $this->failure('Could not reach Paystack. Please try again.');
        }

        $httpCode = (int) ($response['http_code'] ?? 0);
        $raw = (string) ($response['body'] ?? '');

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $this->failure(
                $httpCode >= 200 && $httpCode < 300
                    ? 'Paystack returned an unreadable response.'
                    : 'Paystack request failed (HTTP ' . $httpCode . ').'
            );
        }

        // Paystack reports API errors as {"status":false,"message":...}
        // on 4xx/5xx as well — surface that message when present.
        if ($httpCode < 200 || $httpCode >= 300 || empty($decoded['status'])) {
            $message = isset($decoded['message']) && is_string($decoded['message'])
                ? mb_substr($decoded['message'], 0, 200)
                : 'Paystack request failed (HTTP ' . $httpCode . ').';
            return [
                'success' => false,
                'message' => $message,
                'data' => null,
            ];
        }

        return [
            'success' => true,
            'message' => 'OK',
            'data' => $decoded['data'] ?? null,
        ];
    }

    // Default cURL transport with connect/total timeouts. Returns
    // ['http_code' => int, 'body' => string]; throws PaystackException
    // on transport-level failure. The secret key travels only inside
    // the Authorization header — it is never part of the URL or body.
    private function curlTransport(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TOTAL_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $errno = curl_errno($ch);
            curl_close($ch);
            throw new PaystackException('cURL error ' . $errno);
        }

        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['http_code' => $httpCode, 'body' => (string) $raw];
    }

    private function failure(string $message): array
    {
        return ['success' => false, 'message' => $message, 'data' => null];
    }
}
