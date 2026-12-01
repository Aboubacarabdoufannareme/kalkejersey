<?php

// Paystack payment-attempt tracking and shared settlement.
//
// createAttempt() records a hosted-checkout attempt against an
// existing kj_payments row. The expected amount is ALWAYS derived
// from the payment record server-side — callers can never supply it.
//
// settleByReference() is the single settlement path that both the
// browser callback and the webhook will call (later phases). It
// performs a fresh server-to-server Paystack verification itself —
// callback parameters and webhook payloads are never trusted as
// proof of payment.
//
// Settlement rules (all enforced inside one transaction with row
// locks):
//  - the attempt must exist and belong to the locked payment+order
//  - Paystack verify must report status 'success'
//  - verified reference, amount (pesewas) and currency must match
//    the attempt and the kj_payments record exactly
//  - the payment must still be pending/processing
//  - no other payment on the order may already be successful
//  - the order must not be cancelled, paid or refunded
// Replays are idempotent: an already-successful attempt returns
// success without changes; terminal attempts are rejected.

require_once __DIR__ . '/../services/Paystack.php';

class PaystackSettlement
{
    private PDO $connection;
    private Paystack $paystack;

    public function __construct(PDO $connection, Paystack $paystack)
    {
        $this->connection = $connection;
        $this->paystack = $paystack;
    }

    // ---------- attempt creation ----------

    // Record a new Paystack attempt for a payment. Returns
    // ['success'=>bool,'message'=>string,'attempt_id'=>?int].
    //
    // $reference must be unique (enforced by uq_kj_paystack_attempts_reference).
    // $options may contain: access_code, authorization_url, metadata.
    // Amount and currency are read from kj_payments — never from input.
    public function createAttempt(int $paymentId, string $reference, array $options = []): array
    {
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 150
            || preg_match('/[\x00-\x1F\x7F]/', $reference)) {
            return $this->failure('A valid unique reference is required.');
        }

        $statement = $this->connection->prepare("
            SELECT id, order_id, amount, currency, payment_status
            FROM kj_payments
            WHERE id = :id
            LIMIT 1
        ");
        $statement->execute(['id' => $paymentId]);
        $payment = $statement->fetch();

        if (!$payment) {
            return $this->failure('Payment record not found.');
        }
        if (!in_array($payment['payment_status'], ['pending', 'processing'], true)) {
            return $this->failure('Payment is not open for a new attempt.');
        }

        try {
            $amountPesewas = Paystack::toPesewas((string) $payment['amount']);
        } catch (PaystackException $e) {
            return $this->failure('Payment amount cannot be converted to pesewas.');
        }

        $currency = strtoupper((string) $payment['currency']);
        if ($currency !== 'GHS') {
            return $this->failure('Only GHS payments can use Paystack.');
        }

        $metadata = $options['metadata'] ?? null;
        $metadataJson = null;
        if (is_array($metadata) && !empty($metadata)) {
            $encoded = json_encode($metadata, JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $metadataJson = mb_substr($encoded, 0, 60000);
            }
        }

        $accessCode = isset($options['access_code'])
            ? mb_substr(trim((string) $options['access_code']), 0, 100) : null;
        $authUrl = isset($options['authorization_url'])
            ? mb_substr(trim((string) $options['authorization_url']), 0, 500) : null;

        try {
            $insert = $this->connection->prepare("
                INSERT INTO kj_paystack_attempts (
                    payment_id,
                    order_id,
                    reference,
                    amount_pesewas,
                    currency,
                    status,
                    access_code,
                    authorization_url,
                    metadata
                ) VALUES (
                    :payment_id,
                    :order_id,
                    :reference,
                    :amount_pesewas,
                    :currency,
                    'initialized',
                    :access_code,
                    :authorization_url,
                    :metadata
                )
            ");
            $insert->execute([
                'payment_id' => (int) $payment['id'],
                'order_id' => (int) $payment['order_id'],
                'reference' => $reference,
                'amount_pesewas' => $amountPesewas,
                'currency' => $currency,
                'access_code' => $accessCode !== '' ? $accessCode : null,
                'authorization_url' => $authUrl !== '' ? $authUrl : null,
                'metadata' => $metadataJson,
            ]);
        } catch (PDOException $error) {
            // uq_kj_paystack_attempts_reference rejects duplicates.
            if (($error->errorInfo[1] ?? null) === 1062) {
                return $this->failure('This payment reference is already in use.');
            }
            error_log($error->getMessage());
            return $this->failure('Could not record the payment attempt.');
        }

        return [
            'success' => true,
            'message' => 'Payment attempt recorded.',
            'attempt_id' => (int) $this->connection->lastInsertId(),
        ];
    }

    public function getAttemptByReference(string $reference): ?array
    {
        $statement = $this->connection->prepare("
            SELECT * FROM kj_paystack_attempts
            WHERE reference = :reference
            LIMIT 1
        ");
        $statement->execute(['reference' => $reference]);
        $attempt = $statement->fetch();

        return $attempt === false ? null : $attempt;
    }

    // ---------- checkout / retry support ----------

    // Return the order + its open Paystack payment when the order is
    // eligible for (re)payment, else null. Eligibility: order exists,
    // is not cancelled, order payment_status is not paid/refunded,
    // and a kj_payments row with method 'paystack' is still
    // pending/processing. Callers MUST still enforce ownership —
    // this method only answers "is it payable", never "may you pay".
    public function getPayableContext(int $orderId): ?array
    {
        $orderStatement = $this->connection->prepare("
            SELECT id, order_number, user_id, customer_email,
                   currency, total_amount, order_status, payment_status
            FROM kj_orders
            WHERE id = :id
            LIMIT 1
        ");
        $orderStatement->execute(['id' => $orderId]);
        $order = $orderStatement->fetch();

        if (!$order
            || $order['order_status'] === 'cancelled'
            || in_array($order['payment_status'], ['paid', 'refunded'], true)) {
            return null;
        }

        $paymentStatement = $this->connection->prepare("
            SELECT id, order_id, payment_method, payment_status,
                   amount, currency
            FROM kj_payments
            WHERE order_id = :order_id
              AND payment_method = 'paystack'
              AND payment_status IN ('pending', 'processing')
            ORDER BY id DESC
            LIMIT 1
        ");
        $paymentStatement->execute(['order_id' => $orderId]);
        $payment = $paymentStatement->fetch();

        if (!$payment) {
            return null;
        }

        return ['order' => $order, 'payment' => $payment];
    }

    // Store the hosted-checkout session details returned by Paystack
    // initialize on an open attempt. Never overwrites a settled or
    // closed attempt.
    public function attachSession(int $attemptId, string $accessCode, string $authUrl): bool
    {
        $accessCode = mb_substr(trim($accessCode), 0, 100);
        $authUrl = mb_substr(trim($authUrl), 0, 500);
        if ($accessCode === '' || $authUrl === '') {
            return false;
        }

        $stmt = $this->connection->prepare("
            UPDATE kj_paystack_attempts
            SET access_code = :access_code,
                authorization_url = :auth_url
            WHERE id = :id
              AND status IN ('initialized', 'pending')
        ");
        $stmt->execute([
            'access_code' => $accessCode,
            'auth_url' => $authUrl,
            'id' => $attemptId,
        ]);

        return $stmt->rowCount() === 1;
    }

    // Public wrapper for closing an attempt after a failed
    // initialization — the order/payment stay untouched and a fresh
    // attempt with a new reference can be created later.
    public function failAttemptInit(int $attemptId, string $reason): void
    {
        $this->markAttemptTerminal($attemptId, 'failed', $reason);
    }

    // Full "start a Paystack payment" flow for an eligible order:
    //   1. resolve the open paystack payment + order server-side
    //   2. create an attempt with a fresh unique reference
    //   3. initialize the Paystack transaction (amount in pesewas
    //      derived from the payment record — never from input)
    //   4. attach the returned session to the attempt
    // Returns ['success'=>bool,'message'=>string,
    //          'authorization_url'=>?string,'reference'=>?string].
    public function startAttempt(int $orderId): array
    {
        $context = $this->getPayableContext($orderId);
        if ($context === null) {
            return [
                'success' => false,
                'message' => 'This order is not eligible for online payment.',
                'authorization_url' => null,
                'reference' => null,
            ];
        }

        $order = $context['order'];
        $payment = $context['payment'];

        // Fresh unique reference per attempt. Earlier references are
        // never reused or overwritten.
        $reference = null;
        for ($i = 0; $i < 5; $i++) {
            $candidate = 'KJPS-' . $payment['id'] . '-'
                . strtoupper(bin2hex(random_bytes(4)));
            if ($this->getAttemptByReference($candidate) === null) {
                $reference = $candidate;
                break;
            }
        }
        if ($reference === null) {
            return [
                'success' => false,
                'message' => 'Could not generate a payment reference.',
                'authorization_url' => null,
                'reference' => null,
            ];
        }

        $created = $this->createAttempt((int) $payment['id'], $reference, [
            'metadata' => [
                'order_id' => (int) $order['id'],
                'payment_id' => (int) $payment['id'],
            ],
        ]);
        if (!$created['success']) {
            return [
                'success' => false,
                'message' => $created['message'],
                'authorization_url' => null,
                'reference' => null,
            ];
        }

        $attemptId = (int) $created['attempt_id'];
        $attempt = $this->getAttemptByReference($reference);

        $init = $this->paystack->initializeTransaction([
            'email' => (string) $order['customer_email'],
            'amount' => (int) $attempt['amount_pesewas'],
            'reference' => $reference,
            'metadata' => [
                'order_id' => (int) $order['id'],
                'payment_id' => (int) $payment['id'],
                'attempt_id' => $attemptId,
            ],
        ]);

        if (!$init['success']) {
            // Order and payment stay pending/unpaid; the failed
            // attempt keeps its reference for audit and a retry will
            // create a brand-new one.
            $this->failAttemptInit($attemptId, 'Initialization failed');
            return [
                'success' => false,
                'message' => 'Online payment could not be started. '
                    . 'Please try again.',
                'authorization_url' => null,
                'reference' => null,
            ];
        }

        $this->attachSession(
            $attemptId,
            (string) $init['data']['access_code'],
            (string) $init['data']['authorization_url']
        );

        return [
            'success' => true,
            'message' => 'Payment initialized.',
            'authorization_url' => (string) $init['data']['authorization_url'],
            'reference' => $reference,
        ];
    }

    // ---------- settlement ----------

    // Settle the payment attempt identified by its Paystack reference.
    // Performs a fresh server-to-server verification through the
    // injected Paystack client — callers must not pass verification
    // results in.
    //
    // Returns ['success'=>bool,'message'=>string,
    //          'already_settled'=>bool,'order_id'=>?int].
    public function settleByReference(string $reference): array
    {
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 150) {
            return $this->failure('A valid payment reference is required.');
        }

        // ---- phase 1: locate attempt (unlocked read) ----
        $attempt = $this->getAttemptByReference($reference);
        if ($attempt === null) {
            return $this->failure('Unknown payment reference.');
        }

        // Idempotent replay: already settled — confirm consistency and
        // return success without touching anything.
        if ($attempt['status'] === 'successful') {
            return [
                'success' => true,
                'message' => 'Payment already settled.',
                'already_settled' => true,
                'order_id' => (int) $attempt['order_id'],
            ];
        }
        if (in_array($attempt['status'], ['failed', 'abandoned'], true)) {
            return $this->failure('This payment attempt is already closed.');
        }

        // ---- phase 2: server-to-server verification ----
        // Done BEFORE the write transaction so row locks are not held
        // during the HTTP call.
        $verify = $this->paystack->verifyTransaction($reference);
        if (!$verify['success']) {
            // Transient API failure — leave the attempt open for retry.
            // 'retryable' tells webhook callers to ask Paystack to
            // redeliver the event later.
            return [
                'success' => false,
                'message' => 'Payment verification is temporarily unavailable.',
                'already_settled' => false,
                'order_id' => null,
                'retryable' => true,
            ];
        }

        $tx = $verify['data'];
        $txStatus = (string) ($tx['status'] ?? '');

        // Terminal non-success states close the attempt but never
        // touch the payment or order — the customer may retry with a
        // new attempt.
        if (in_array($txStatus, ['failed', 'reversed'], true)) {
            $this->markAttemptTerminal(
                (int) $attempt['id'], 'failed',
                'Paystack status: ' . $txStatus
            );
            return $this->failure('The payment was not completed.');
        }
        if ($txStatus === 'abandoned') {
            $this->markAttemptTerminal(
                (int) $attempt['id'], 'abandoned', 'Paystack status: abandoned'
            );
            return $this->failure('The payment was abandoned.');
        }
        if ($txStatus !== 'success') {
            // pending/ongoing/queued — customer has not finished.
            return $this->failure('Payment is not yet completed.');
        }

        // Paystack confirmed a successful charge — keep the provider
        // reference as evidence for any attempt that cannot settle.
        $providerRef = isset($tx['provider_reference'])
            ? mb_substr((string) $tx['provider_reference'], 0, 64)
            : null;

        // ---- phase 3: atomic settlement ----
        try {
            $this->connection->beginTransaction();

            // Lock attempt -> order -> payment in a fixed order.
            $attemptLock = $this->connection->prepare("
                SELECT id, payment_id, order_id, reference,
                       amount_pesewas, currency, status
                FROM kj_paystack_attempts
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $attemptLock->execute(['id' => (int) $attempt['id']]);
            $lockedAttempt = $attemptLock->fetch();

            if (!$lockedAttempt
                || !in_array($lockedAttempt['status'], ['initialized', 'pending'], true)) {
                $this->connection->rollBack();
                return $this->failure('This payment attempt is no longer open.');
            }

            $orderLock = $this->connection->prepare("
                SELECT id, order_number, order_status, payment_status,
                       total_amount, currency
                FROM kj_orders
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $orderLock->execute(['id' => (int) $lockedAttempt['order_id']]);
            $order = $orderLock->fetch();

            $paymentLock = $this->connection->prepare("
                SELECT id, order_id, payment_method, payment_status,
                       amount, currency
                FROM kj_payments
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");
            $paymentLock->execute(['id' => (int) $lockedAttempt['payment_id']]);
            $payment = $paymentLock->fetch();

            if (!$order || !$payment
                || (int) $payment['order_id'] !== (int) $order['id']
                || (int) $payment['id'] !== (int) $lockedAttempt['payment_id']
                || (int) $order['id'] !== (int) $lockedAttempt['order_id']) {
                $this->connection->rollBack();
                return $this->failure('Payment records are inconsistent.');
            }

            // Order must be payable: not cancelled, not already
            // paid/refunded at order level. A verified-successful
            // charge here means money may have been collected on a
            // closed order — flag for review, never silently fail.
            if ($order['order_status'] === 'cancelled'
                || in_array($order['payment_status'], ['paid', 'refunded'], true)) {
                $this->connection->rollBack();
                $this->markAttemptReviewRequired(
                    (int) $lockedAttempt['id'], $providerRef,
                    'Verified successful charge on an order that cannot '
                    . 'accept payment — investigate for a duplicate or '
                    . 'erroneous charge'
                );
                return $this->failure('This order cannot accept payment.');
            }

            // Payment must still be open.
            if (!in_array($payment['payment_status'], ['pending', 'processing'], true)) {
                $this->connection->rollBack();
                $this->markAttemptReviewRequired(
                    (int) $lockedAttempt['id'], $providerRef,
                    'Verified successful charge but the payment was '
                    . 'already settled by another attempt'
                );
                return $this->failure('This payment has already been processed.');
            }

            // Only one successful payment per order.
            $successCheck = $this->connection->prepare("
                SELECT COUNT(*)
                FROM kj_payments
                WHERE order_id = :order_id
                  AND id != :payment_id
                  AND payment_status = 'successful'
            ");
            $successCheck->execute([
                'order_id' => (int) $order['id'],
                'payment_id' => (int) $payment['id'],
            ]);
            if ((int) $successCheck->fetchColumn() > 0) {
                $this->connection->rollBack();
                // Paystack verified this charge as successful but the
                // order already has a settled payment — the customer
                // may have paid twice. Preserve evidence for refund.
                $this->markAttemptReviewRequired(
                    (int) $lockedAttempt['id'], $providerRef,
                    'Verified successful charge but the order already '
                    . 'has a successful payment — possible duplicate '
                    . 'charge, refund may be required'
                );
                return $this->failure(
                    'Another payment for this order has already succeeded.'
                );
            }

            // Reference must match exactly what was verified.
            if ((string) $tx['reference'] !== (string) $lockedAttempt['reference']) {
                $this->connection->rollBack();
                $this->markAttemptReviewRequired(
                    (int) $lockedAttempt['id'], $providerRef,
                    'Verified charge reference does not match the attempt'
                );
                return $this->failure('Transaction reference mismatch.');
            }

            // Amount: verified pesewas must equal the attempt's
            // expected pesewas AND the live payment record converted
            // to pesewas. Currency must be GHS on every side.
            $paymentPesewas = Paystack::toPesewas((string) $payment['amount']);
            if ((int) $tx['amount'] !== (int) $lockedAttempt['amount_pesewas']
                || (int) $lockedAttempt['amount_pesewas'] !== $paymentPesewas
                || strtoupper((string) $tx['currency']) !== 'GHS'
                || strtoupper((string) $lockedAttempt['currency']) !== 'GHS'
                || strtoupper((string) $payment['currency']) !== 'GHS'
                || strtoupper((string) $order['currency']) !== 'GHS') {
                $this->connection->rollBack();
                $this->markAttemptReviewRequired(
                    (int) $lockedAttempt['id'], $providerRef,
                    'Verified charge amount or currency does not match '
                    . 'the order — possible incorrect charge'
                );
                return $this->failure('Transaction amount or currency mismatch.');
            }

            // ---- writes (single transaction) ----

            $attemptUpdate = $this->connection->prepare("
                UPDATE kj_paystack_attempts
                SET status = 'successful',
                    provider_reference = :provider_reference,
                    settled_at = NOW(),
                    error_message = NULL
                WHERE id = :id
                  AND status IN ('initialized', 'pending')
            ");
            $attemptUpdate->execute([
                'provider_reference' => isset($tx['provider_reference'])
                    ? mb_substr((string) $tx['provider_reference'], 0, 64) : null,
                'id' => (int) $lockedAttempt['id'],
            ]);
            if ($attemptUpdate->rowCount() !== 1) {
                $this->connection->rollBack();
                return $this->failure('This payment attempt is no longer open.');
            }

            $paymentUpdate = $this->connection->prepare("
                UPDATE kj_payments
                SET payment_status = 'successful',
                    paid_at = NOW(),
                    transaction_reference = :reference,
                    payment_provider = 'paystack'
                WHERE id = :id
                  AND payment_status IN ('pending', 'processing')
            ");
            $paymentUpdate->execute([
                'reference' => (string) $lockedAttempt['reference'],
                'id' => (int) $payment['id'],
            ]);
            if ($paymentUpdate->rowCount() !== 1) {
                $this->connection->rollBack();
                return $this->failure('This payment has already been processed.');
            }

            $orderUpdate = $this->connection->prepare("
                UPDATE kj_orders
                SET payment_status = 'paid'
                WHERE id = :id
                  AND payment_status NOT IN ('paid', 'refunded')
            ");
            $orderUpdate->execute(['id' => (int) $order['id']]);
            if ($orderUpdate->rowCount() !== 1) {
                $this->connection->rollBack();
                return $this->failure('Order payment status could not be updated.');
            }

            // Audit row: fulfilment status unchanged (same-status
            // convention used for payment events).
            $channel = (string) ($tx['channel'] ?? 'unknown');
            $history = $this->connection->prepare("
                INSERT INTO kj_order_status_history (
                    order_id, changed_by, previous_status, new_status, notes
                ) VALUES (
                    :order_id, NULL, :status, :status, :notes
                )
            ");
            $history->execute([
                'order_id' => (int) $order['id'],
                'status' => (string) $order['order_status'],
                'notes' => 'Paystack payment verified (reference: '
                    . $lockedAttempt['reference'] . ', channel: ' . $channel . ')',
            ]);

            $this->connection->commit();

            return [
                'success' => true,
                'message' => 'Payment settled successfully.',
                'already_settled' => false,
                'order_id' => (int) $order['id'],
                'order_number' => (string) $order['order_number'],
            ];
        } catch (PDOException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log($error->getMessage());

            // Duplicate provider/reference pair on kj_payments.
            if (($error->errorInfo[1] ?? null) === 1062
                && str_contains($error->getMessage(), 'uq_kj_payments_provider_ref')) {
                return $this->failure(
                    'This transaction reference has already been recorded.'
                );
            }
            return $this->failure('Could not settle the payment. Please try again.');
        }
    }

    // Flag an attempt whose Paystack charge VERIFIED as successful but
    // could not settle (duplicate payment, closed order, amount
    // mismatch). The provider reference is preserved as evidence —
    // this is NOT an ordinary failure and must be reviewed by an
    // administrator (possible refund via the Paystack dashboard).
    private function markAttemptReviewRequired(
        int $attemptId,
        ?string $providerReference,
        string $reason
    ): void {
        try {
            $stmt = $this->connection->prepare("
                UPDATE kj_paystack_attempts
                SET status = 'review_required',
                    provider_reference = COALESCE(:pref, provider_reference),
                    error_message = :error
                WHERE id = :id
                  AND status IN ('initialized', 'pending')
            ");
            $stmt->execute([
                'pref' => $providerReference,
                'error' => mb_substr($reason, 0, 255),
                'id' => $attemptId,
            ]);
        } catch (PDOException $e) {
            error_log('Attempt review flag failed: ' . $e->getMessage());
        }
    }

    // Close an attempt without touching payment/order. Used for
    // terminal Paystack statuses (failed/abandoned).
    private function markAttemptTerminal(int $attemptId, string $status, string $error): void
    {
        try {
            $stmt = $this->connection->prepare("
                UPDATE kj_paystack_attempts
                SET status = :status, error_message = :error
                WHERE id = :id
                  AND status IN ('initialized', 'pending')
            ");
            $stmt->execute([
                'status' => $status,
                'error' => mb_substr($error, 0, 255),
                'id' => $attemptId,
            ]);
        } catch (PDOException $e) {
            error_log('Attempt status update failed: ' . $e->getMessage());
        }
    }

    // ---- reconciliation (disputes / external refunds) ----

    // Locate a settled Paystack attempt by any reference Paystack may
    // send in a dispute/refund webhook: our attempt reference or the
    // stored Paystack transaction id (provider_reference). The
    // payment's transaction_reference is deliberately NOT matched —
    // it always equals the settled attempt's own reference, and
    // matching it would let a newer unrelated attempt on the same
    // payment shadow the correct row. Returns null when nothing
    // correlates — callers must then leave everything unchanged.
    public function findReconciliationTarget(string $reference): ?array
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        try {
            $stmt = $this->connection->prepare("
                SELECT
                    a.id AS attempt_id,
                    a.order_id,
                    a.payment_id,
                    a.reference AS attempt_reference,
                    a.provider_reference,
                    a.status AS attempt_status,
                    p.payment_status
                FROM kj_paystack_attempts a
                JOIN kj_payments p ON p.id = a.payment_id
                WHERE a.reference = :r1
                   OR a.provider_reference = :r2
                ORDER BY a.id DESC
                LIMIT 1
            ");
            $stmt->execute([
                'r1' => $reference,
                'r2' => $reference,
            ]);
            $row = $stmt->fetch();

            return $row ?: null;
        } catch (PDOException $e) {
            error_log('Reconciliation lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    // Append a reconciliation warning to the order's status history
    // (same-status convention used for payment events). Never changes
    // order/payment status. Returns false when the order does not
    // exist so the webhook can be retried.
    public function recordReconciliationAlert(int $orderId, string $note): bool
    {
        try {
            $order = $this->connection->prepare(
                'SELECT id, order_status FROM kj_orders WHERE id = :id LIMIT 1'
            );
            $order->execute(['id' => $orderId]);
            $row = $order->fetch();
            if (!$row) {
                return false;
            }

            $history = $this->connection->prepare("
                INSERT INTO kj_order_status_history (
                    order_id, changed_by, previous_status, new_status, notes
                ) VALUES (
                    :order_id, NULL, :status, :status, :notes
                )
            ");
            $history->execute([
                'order_id' => $orderId,
                'status' => (string) $row['order_status'],
                'notes' => mb_substr($note, 0, 500),
            ]);

            return true;
        } catch (PDOException $e) {
            error_log('Reconciliation alert failed: ' . $e->getMessage());
            return false;
        }
    }

    private function failure(string $message): array
    {
        return [
            'success' => false,
            'message' => $message,
            'already_settled' => false,
            'order_id' => null,
            'retryable' => false,
        ];
    }
}
