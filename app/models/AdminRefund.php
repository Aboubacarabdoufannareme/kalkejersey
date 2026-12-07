<?php

require_once __DIR__ . '/../services/Money.php';

// Refund management. Manual workflow: admins initiate a refund
// (pending), mark it processing while the money moves through the
// provider, then confirm completion or failure. No provider API is
// integrated — 'completed' means an administrator verified the refund
// actually went through and recorded the provider reference.
//
// Rules enforced here:
//  - only 'successful' payments can be refunded
//  - refund amount can never exceed the remaining refundable amount
//  - payment + refund rows are locked during processing
//  - decimal-safe math via Money (integer minor units)
//  - immutable history: refunds are never edited or deleted
class AdminRefund
{
    private const TRANSITIONS = [
        'pending' => ['processing', 'completed', 'failed', 'cancelled'],
        'processing' => ['completed', 'failed'],
        'completed' => [],
        'failed' => [],
        'cancelled' => [],
    ];

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function getRefundsForOrder(int $orderId): array
    {
        $stmt = $this->connection->prepare("
            SELECT r.*, u.full_name AS initiated_by_name
            FROM kj_refunds r
            LEFT JOIN kj_users u ON u.id = r.initiated_by
            WHERE r.order_id = :oid
            ORDER BY r.id DESC
        ");
        $stmt->execute([':oid' => $orderId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getRefund(int $id): ?array
    {
        $stmt = $this->connection->prepare(
            "SELECT * FROM kj_refunds WHERE id = :id"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    // Amount still refundable on a payment (completed refunds only
    // reduce the refundable balance — pending/processing are reserved
    // but still counted against remaining to prevent over-commit).
    public function refundableRemaining(int $paymentId): ?string
    {
        $stmt = $this->connection->prepare(
            "SELECT amount, payment_status FROM kj_payments WHERE id = :id"
        );
        $stmt->execute([':id' => $paymentId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($payment === false) {
            return null;
        }
        if ($payment['payment_status'] !== 'successful') {
            return '0.00';
        }

        $sum = $this->connection->prepare("
            SELECT COALESCE(SUM(amount),0) FROM kj_refunds
            WHERE payment_id = :pid AND status IN ('pending','processing','completed')
        ");
        $sum->execute([':pid' => $paymentId]);
        $reserved = (string) $sum->fetchColumn();

        $remaining = Money::sub((string) $payment['amount'], $reserved);
        return Money::compare($remaining, '0') < 0 ? '0.00' : $remaining;
    }

    // Initiate a refund. Returns [success, message, refundId].
    public function createRefund(int $paymentId, string $amount, string $reason, int $adminId): array
    {
        $reason = trim(mb_substr($reason, 0, 255));
        if ($reason === '') {
            return [false, 'A refund reason is required.', null];
        }
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $amount) || Money::compare($amount, '0') <= 0) {
            return [false, 'Refund amount must be greater than zero.', null];
        }

        $this->connection->beginTransaction();
        try {
            $stmt = $this->connection->prepare(
                "SELECT id, order_id, amount, payment_status
                 FROM kj_payments WHERE id = :id FOR UPDATE"
            );
            $stmt->execute([':id' => $paymentId]);
            $payment = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($payment === false) {
                $this->connection->rollBack();
                return [false, 'Payment not found.', null];
            }
            if ($payment['payment_status'] !== 'successful') {
                $this->connection->rollBack();
                return [false, 'Only successful payments can be refunded.', null];
            }

            $sum = $this->connection->prepare("
                SELECT COALESCE(SUM(amount),0) FROM kj_refunds
                WHERE payment_id = :pid AND status IN ('pending','processing','completed')
            ");
            $sum->execute([':pid' => $paymentId]);
            $reserved = (string) $sum->fetchColumn();
            $remaining = Money::sub((string) $payment['amount'], $reserved);

            if (Money::compare($amount, $remaining) > 0) {
                $this->connection->rollBack();
                return [false, 'Refund exceeds the refundable amount (GHS ' . $remaining . ' remaining).', null];
            }

            $ins = $this->connection->prepare("
                INSERT INTO kj_refunds
                    (payment_id, order_id, amount, reason, status, initiated_by)
                VALUES (:pid, :oid, :amount, :reason, 'pending', :aid)
            ");
            $ins->execute([
                ':pid' => $paymentId,
                ':oid' => (int) $payment['order_id'],
                ':amount' => $amount,
                ':reason' => $reason,
                ':aid' => $adminId,
            ]);
            $refundId = (int) $this->connection->lastInsertId();
            $this->connection->commit();

            return [true, 'Refund initiated.', $refundId];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Refund creation failed: ' . $e->getMessage());
            return [false, 'Could not create the refund.', null];
        }
    }

    // Advance a refund through its lifecycle.
    // $action: processing | completed | failed | cancelled
    // Returns [success, message].
    public function advanceRefund(int $refundId, string $action, ?string $providerRef, int $adminId): array
    {
        if (!isset(self::TRANSITIONS[$action])) {
            return [false, 'Invalid refund action.'];
        }
        $providerRef = $providerRef !== null ? trim(mb_substr($providerRef, 0, 150)) : null;
        if ($providerRef === '') {
            $providerRef = null;
        }

        $this->connection->beginTransaction();
        try {
            $stmt = $this->connection->prepare(
                "SELECT * FROM kj_refunds WHERE id = :id FOR UPDATE"
            );
            $stmt->execute([':id' => $refundId]);
            $refund = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($refund === false) {
                $this->connection->rollBack();
                return [false, 'Refund not found.'];
            }
            $current = (string) $refund['status'];
            if (!in_array($action, self::TRANSITIONS[$current], true)) {
                $this->connection->rollBack();
                return [false, "Cannot move a {$current} refund to {$action}."];
            }

            $processed = in_array($action, ['completed', 'failed'], true);
            $upd = $this->connection->prepare("
                UPDATE kj_refunds
                SET status = :st,
                    provider_reference = COALESCE(:pref, provider_reference),
                    processed_at = " . ($processed ? 'NOW()' : 'processed_at') . "
                WHERE id = :id
            ");
            $upd->execute([':st' => $action, ':pref' => $providerRef, ':id' => $refundId]);

            // Reconcile payment/order when a refund completes.
            if ($action === 'completed') {
                $this->reconcilePayment((int) $refund['payment_id'], (int) $refund['order_id']);
            }

            $this->connection->commit();
            return [true, 'Refund marked ' . $action . '.'];
        } catch (Throwable $e) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            error_log('Refund update failed: ' . $e->getMessage());
            return [false, 'Could not update the refund.'];
        }
    }

    // After a completed refund, mark the payment 'refunded' only when
    // completed refunds cover the full amount; otherwise it stays
    // 'successful'. Order payment_status follows the same rule.
    private function reconcilePayment(int $paymentId, int $orderId): void
    {
        $pStmt = $this->connection->prepare(
            "SELECT amount, payment_status FROM kj_payments WHERE id = :id FOR UPDATE"
        );
        $pStmt->execute([':id' => $paymentId]);
        $payment = $pStmt->fetch(PDO::FETCH_ASSOC);
        if ($payment === false || $payment['payment_status'] !== 'successful') {
            return;
        }

        $sum = $this->connection->prepare("
            SELECT COALESCE(SUM(amount),0) FROM kj_refunds
            WHERE payment_id = :pid AND status = 'completed'
        ");
        $sum->execute([':pid' => $paymentId]);
        $refunded = (string) $sum->fetchColumn();

        $full = Money::compare($refunded, (string) $payment['amount']) >= 0;
        if (!$full) {
            return; // partial refund — payment stays successful
        }

        $this->connection->prepare(
            "UPDATE kj_payments SET payment_status = 'refunded' WHERE id = :id"
        )->execute([':id' => $paymentId]);

        $this->connection->prepare("
            UPDATE kj_orders SET payment_status = 'refunded'
            WHERE id = :oid AND payment_status = 'paid'
        ")->execute([':oid' => $orderId]);
    }

}
