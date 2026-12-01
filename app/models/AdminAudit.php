<?php

// Shared audit log for administrative actions. Every sensitive admin
// operation should record who did what and when.
class AdminAudit
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    // $adminId is NULL for events with no authenticated actor, e.g.
    // failed administrator logins. This method never throws: an audit
    // failure is diagnostics, not a reason to fail the business
    // operation that triggered it.
    public function log(?int $adminId, string $action, ?string $targetType = null, ?int $targetId = null, ?string $details = null): void
    {
        try {
            $this->connection->prepare("
                INSERT INTO kj_admin_activity (admin_user_id, action, target_type, target_id, details)
                VALUES (:aid, :action, :tt, :tid, :details)
            ")->execute([
                ':aid' => $adminId,
                ':action' => mb_substr($action, 0, 100),
                ':tt' => $targetType !== null ? mb_substr($targetType, 0, 50) : null,
                ':tid' => $targetId,
                ':details' => $details !== null ? mb_substr($details, 0, 2000) : null,
            ]);
        } catch (Throwable $e) {
            error_log('AdminAudit::log failed: ' . $e->getMessage());
        }
    }

    public function recent(int $limit = 50): array
    {
        $stmt = $this->connection->prepare("
            SELECT a.*, u.full_name AS admin_name, u.email AS admin_email
            FROM kj_admin_activity a
            LEFT JOIN kj_users u ON u.id = a.admin_user_id
            ORDER BY a.id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
