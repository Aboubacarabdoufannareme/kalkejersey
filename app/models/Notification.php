<?php

// In-app notification center backed by kj_notifications
// (channel = 'in_app'). Admin notifications use recipient='admin' and
// user_id NULL; customer notifications carry user_id + recipient email.
// 'sent' means delivered to the in-app inbox — no external delivery
// is claimed. Email/WhatsApp remain future integrations.
class Notification
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function notifyAdmins(string $subject, string $message, ?int $orderId = null): void
    {
        $this->insert(null, 'admin', $subject, $message, $orderId);
    }

    public function notifyCustomer(int $userId, string $email, string $subject, string $message, ?int $orderId = null): void
    {
        $this->insert($userId, $email, $subject, $message, $orderId);
    }

    private function insert(?int $userId, string $recipient, string $subject, string $message, ?int $orderId): void
    {
        $this->connection->prepare("
            INSERT INTO kj_notifications
                (order_id, user_id, recipient, channel, subject, message,
                 notification_status, sent_at)
            VALUES (:oid, :uid, :recipient, 'in_app', :subject, :message,
                    'sent', NOW())
        ")->execute([
            ':oid' => $orderId,
            ':uid' => $userId,
            ':recipient' => mb_substr($recipient, 0, 150),
            ':subject' => mb_substr($subject, 0, 200),
            ':message' => $message,
        ]);
    }

    public function unreadAdminCount(): int
    {
        return (int) $this->connection->query("
            SELECT COUNT(*) FROM kj_notifications
            WHERE channel = 'in_app' AND recipient = 'admin' AND read_at IS NULL
        ")->fetchColumn();
    }

    public function listAdminNotifications(int $limit = 50): array
    {
        $stmt = $this->connection->prepare("
            SELECT * FROM kj_notifications
            WHERE channel = 'in_app' AND recipient = 'admin'
            ORDER BY id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markAdminRead(): void
    {
        $this->connection->exec("
            UPDATE kj_notifications SET read_at = NOW()
            WHERE channel = 'in_app' AND recipient = 'admin' AND read_at IS NULL
        ");
    }

    public function unreadCustomerCount(int $userId): int
    {
        $stmt = $this->connection->prepare("
            SELECT COUNT(*) FROM kj_notifications
            WHERE channel = 'in_app' AND user_id = :uid AND read_at IS NULL
        ");
        $stmt->execute([':uid' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    public function listCustomerNotifications(int $userId, int $limit = 50): array
    {
        $stmt = $this->connection->prepare("
            SELECT * FROM kj_notifications
            WHERE channel = 'in_app' AND user_id = :uid
            ORDER BY id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markCustomerRead(int $userId): void
    {
        $stmt = $this->connection->prepare("
            UPDATE kj_notifications SET read_at = NOW()
            WHERE channel = 'in_app' AND user_id = :uid AND read_at IS NULL
        ");
        $stmt->execute([':uid' => $userId]);
    }
}
