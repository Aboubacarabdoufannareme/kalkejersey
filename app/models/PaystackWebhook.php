<?php

// Paystack webhook event handling: persistence, deduplication and
// dispatch to the shared settlement path.
//
// Deduplication strategy: Paystack does not send a stable per-event
// id in the payload, so the dedupe key is a SHA-256 hash of the exact
// raw request body — an identical redelivery produces the identical
// key and is rejected by the UNIQUE constraint on
// kj_paystack_events.dedupe_key.
//
// Events are inserted as 'received' BEFORE processing and only marked
// 'processed' after settlement completes, so an interrupted request
// can be safely retried: a repeated delivery finds the 'received'
// row and resumes processing.
//
// No database locks are held while Paystack's API is called —
// settlement performs its verification before opening its write
// transaction.

require_once __DIR__ . '/../services/Paystack.php';
require_once __DIR__ . '/PaystackSettlement.php';

class PaystackWebhook
{
    // Event types that can move money and therefore go through the
    // shared settlement path (which re-verifies server-to-server).
    private const SETTLE_EVENTS = ['charge.success', 'charge.failed'];

    // Post-settlement reconciliation events (official Paystack event
    // names). These never change order/payment state — they only
    // correlate to a stored attempt and append a visible warning to
    // the order's status history for administrator review.
    //
    //   charge.dispute.create / charge.dispute.resolve — card chargeback
    //     lifecycle (Ghana MoMo disputes surface through these too).
    //   refund.processed — a refund completed on Paystack's side
    //     (external refund; our refund workflow is manual).
    //
    // There is no charge-reversal webhook event for customer payments
    // (transfer.reversed applies to payouts only); a reversal after
    // settlement is detected via verify status 'reversed' on the next
    // settlement attempt for that reference — see docs.
    private const RECONCILE_EVENTS = [
        'charge.dispute.create',
        'charge.dispute.resolve',
        'refund.processed',
    ];

    private PDO $connection;
    private PaystackSettlement $settlement;

    public function __construct(PDO $connection, PaystackSettlement $settlement)
    {
        $this->connection = $connection;
        $this->settlement = $settlement;
    }

    // Process a signature-verified webhook payload.
    //
    // $payload   — decoded JSON body (array)
    // $dedupeKey — deterministic unique key for this delivery
    // $rawBody   — exact raw request body (stored, truncated)
    //
    // Returns ['http' => int, 'result' => string] for the endpoint.
    public function handleEvent(array $payload, string $dedupeKey, string $rawBody): array
    {
        $event = (string) ($payload['event'] ?? '');
        $data = isset($payload['data']) && is_array($payload['data'])
            ? $payload['data']
            : [];
        $reference = isset($data['reference']) && is_string($data['reference'])
            ? mb_substr($data['reference'], 0, 150)
            : null;

        // ---- persist event (dedupe) ----
        try {
            $insert = $this->connection->prepare("
                INSERT INTO kj_paystack_events
                    (dedupe_key, event, reference, payload, status)
                VALUES (:key, :event, :reference, :payload, 'received')
            ");
            $insert->execute([
                'key' => mb_substr($dedupeKey, 0, 191),
                'event' => mb_substr($event !== '' ? $event : 'unknown', 0, 50),
                'reference' => $reference,
                'payload' => mb_substr($rawBody, 0, 60000),
            ]);
            $isDuplicate = false;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                error_log('Paystack event insert failed: ' . $e->getMessage());
                return ['http' => 500, 'result' => 'event_store_error'];
            }
            // Duplicate delivery — resume only if not yet processed.
            $isDuplicate = true;
        }

        if ($isDuplicate) {
            $existing = $this->connection->prepare("
                SELECT status FROM kj_paystack_events
                WHERE dedupe_key = :key
                LIMIT 1
            ");
            $existing->execute(['key' => mb_substr($dedupeKey, 0, 191)]);
            $status = $existing->fetchColumn();

            if ($status === 'processed' || $status === 'ignored') {
                return ['http' => 200, 'result' => 'duplicate_ignored'];
            }
            // 'received' or 'failed' — fall through and (re)process.
        }

        // ---- dispatch ----
        $outcome = 'ignored';
        $retryable = false;

        if (in_array($event, self::SETTLE_EVENTS, true) && $reference !== null) {
            $result = $this->settlement->settleByReference($reference);

            if ($result['success']) {
                $outcome = 'processed';
            } elseif (!empty($result['retryable'])) {
                // Transient failure (e.g. Paystack API unreachable):
                // leave the event 'received' and ask Paystack to retry.
                $retryable = true;
                $outcome = 'received';
            } else {
                // Definitive outcome (mismatch, closed attempt, paid
                // order, ...): the event was handled — record it so
                // redeliveries do not reprocess it.
                $outcome = 'processed';
            }
        } elseif (in_array($event, self::RECONCILE_EVENTS, true)) {
            $outcome = $this->handleReconcileEvent($event, $data);
            if ($outcome === 'failed') {
                $retryable = true;
                $outcome = 'received';
            }
        }

        // ---- record outcome ----
        try {
            $update = $this->connection->prepare("
                UPDATE kj_paystack_events
                SET status = :status,
                    processed_at = " . ($outcome === 'received' ? 'processed_at' : 'NOW()') . "
                WHERE dedupe_key = :key
            ");
            $update->execute([
                'status' => $outcome,
                'key' => mb_substr($dedupeKey, 0, 191),
            ]);
        } catch (PDOException $e) {
            error_log('Paystack event update failed: ' . $e->getMessage());
        }

        if ($retryable) {
            return ['http' => 500, 'result' => 'retry_later'];
        }

        return ['http' => 200, 'result' => $outcome];
    }

    // Handle a signature-verified dispute/refund event. The payload is
    // authentic (HMAC verified) but still only a *report* — we never
    // trust it to change state. We correlate it to a stored attempt
    // and, only when that attempt actually settled successfully,
    // append a reconciliation warning to the order's history.
    // Uncorrelatable events change nothing and are 'ignored'.
    private function handleReconcileEvent(string $eventType, array $data): string
    {
        $reference = $this->extractReference($data);
        if ($reference === null) {
            return 'ignored';
        }

        $target = $this->settlement->findReconciliationTarget($reference);
        if ($target === null) {
            return 'ignored';
        }

        // Only warn about charges Paystack actually collected:
        // settled attempts and review_required duplicates (verified
        // successful but unsettled). Events against failed/abandoned
        // attempts need no action.
        if (!in_array($target['attempt_status'] ?? '',
                ['successful', 'review_required'], true)) {
            return 'ignored';
        }

        $note = 'Paystack reconciliation alert: ' . $eventType
            . ' reported for payment reference '
            . $target['attempt_reference']
            . (!empty($target['provider_reference'])
                ? ' (Paystack transaction ' . $target['provider_reference'] . ')'
                : '')
            . '. Order and payment records are unchanged — verify the '
            . 'transaction in the Paystack dashboard and reconcile '
            . 'manually if funds moved.';

        return $this->settlement->recordReconciliationAlert(
            (int) $target['order_id'],
            $note
        ) ? 'processed' : 'failed';
    }

    // Paystack dispute/refund payloads carry the transaction reference
    // under different keys depending on event type — check the known
    // shapes, including the nested transaction object.
    private function extractReference(array $data): ?string
    {
        $candidates = [
            $data['reference'] ?? null,
            $data['transaction_reference'] ?? null,
        ];

        $transaction = $data['transaction'] ?? null;
        if (is_array($transaction)) {
            $candidates[] = $transaction['reference'] ?? null;
            $candidates[] = isset($transaction['id'])
                ? (string) $transaction['id'] : null;
        }

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return mb_substr(trim((string) $candidate), 0, 150);
            }
        }

        return null;
    }
}
