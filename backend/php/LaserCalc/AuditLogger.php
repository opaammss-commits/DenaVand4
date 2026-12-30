<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use PDO;

/**
 * Redacted audit and synchronization activity logger.
 * NEVER records passwords, OTPs, tokens, pairing codes, or sensitive customer data.
 */
final class AuditLogger
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed>|null $details
     */
    public function logAudit(
        string $eventType,
        string $safeMessage,
        string $severity = 'info',
        string $result = 'success',
        string $actorType = 'system',
        ?int $actorUserId = null,
        ?int $deviceId = null,
        ?string $relatedEntityType = null,
        ?string $relatedEntityId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?array $details = null
    ): void {
        $allowedSeverity = ['info', 'warning', 'error', 'security'];
        $allowedResult = ['success', 'failure', 'blocked', 'warning'];
        $allowedActor = ['admin', 'device', 'system', 'anonymous'];

        $safeDetails = SecurityHelper::redactForLog($details);

        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_audit_logs
             (integration_key, event_type, severity, result, actor_type, actor_user_id, device_id,
              related_entity_type, related_entity_id, ip_address, user_agent, safe_message, details_json)
             VALUES
             (\'lasercalc\', :event_type, :severity, :result, :actor_type, :actor_user_id, :device_id,
              :entity_type, :entity_id, :ip_address, :user_agent, :safe_message, :details_json)'
        );
        $stmt->execute([
            ':event_type' => SecurityHelper::safeTruncate($eventType, 64),
            ':severity' => in_array($severity, $allowedSeverity, true) ? $severity : 'info',
            ':result' => in_array($result, $allowedResult, true) ? $result : 'success',
            ':actor_type' => in_array($actorType, $allowedActor, true) ? $actorType : 'system',
            ':actor_user_id' => $actorUserId,
            ':device_id' => $deviceId,
            ':entity_type' => $relatedEntityType !== null ? SecurityHelper::safeTruncate($relatedEntityType, 40) : null,
            ':entity_id' => $relatedEntityId !== null ? SecurityHelper::safeTruncate($relatedEntityId, 64) : null,
            ':ip_address' => SecurityHelper::normalizeIp($ipAddress),
            ':user_agent' => $userAgent !== null ? SecurityHelper::safeTruncate($userAgent, 200) : null,
            ':safe_message' => SecurityHelper::safeTruncate($safeMessage, 400),
            ':details_json' => $safeDetails !== null ? json_encode($safeDetails, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }

    /**
     * @param array<string, mixed>|null $meta
     */
    public function logSync(
        ?int $jobId,
        ?int $deviceId,
        string $resourceType,
        string $direction,
        string $result,
        string $message,
        ?string $entityId = null,
        ?array $meta = null
    ): void {
        $allowedDir = ['pull', 'push', 'system'];
        $allowedResult = ['success', 'warning', 'conflict', 'skipped', 'error'];
        $safeMeta = SecurityHelper::redactForLog($meta);

        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_sync_logs
             (job_id, device_id, resource_type, entity_id, direction, result, message, meta_json)
             VALUES
             (:job_id, :device_id, :resource_type, :entity_id, :direction, :result, :message, :meta_json)'
        );
        $stmt->execute([
            ':job_id' => $jobId,
            ':device_id' => $deviceId,
            ':resource_type' => SecurityHelper::safeTruncate($resourceType, 40),
            ':entity_id' => $entityId !== null ? SecurityHelper::safeTruncate($entityId, 64) : null,
            ':direction' => in_array($direction, $allowedDir, true) ? $direction : 'system',
            ':result' => in_array($result, $allowedResult, true) ? $result : 'success',
            ':message' => SecurityHelper::safeTruncate($message, 400),
            ':meta_json' => $safeMeta !== null ? json_encode($safeMeta, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }

    /**
     * Paginated, filterable audit activity list for the admin panel.
     *
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function queryAuditLogs(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(10, (int) ($filters['perPage'] ?? 25)));
        $offset = ($page - 1) * $perPage;

        $where = ["l.integration_key = 'lasercalc'"];
        $params = [];

        if (!empty($filters['eventType'])) {
            $where[] = 'l.event_type = :event_type';
            $params[':event_type'] = (string) $filters['eventType'];
        }
        if (!empty($filters['result'])) {
            $where[] = 'l.result = :result';
            $params[':result'] = (string) $filters['result'];
        }
        if (!empty($filters['severity'])) {
            $where[] = 'l.severity = :severity';
            $params[':severity'] = (string) $filters['severity'];
        }
        if (!empty($filters['deviceId'])) {
            $where[] = 'l.device_id = :device_id';
            $params[':device_id'] = (int) $filters['deviceId'];
        }
        if (!empty($filters['q'])) {
            $where[] = '(l.safe_message LIKE :q OR l.event_type LIKE :q OR l.related_entity_id LIKE :q)';
            $params[':q'] = '%' . trim((string) $filters['q']) . '%';
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM integration_audit_logs l WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $dataStmt = $this->pdo->prepare(
            "SELECT l.id, l.event_type, l.severity, l.result, l.actor_type, l.actor_user_id,
                    l.device_id, d.device_uid, d.device_name,
                    l.related_entity_type, l.related_entity_id, l.ip_address,
                    l.safe_message, l.details_json, l.created_at
             FROM integration_audit_logs l
             LEFT JOIN integration_devices d ON d.id = l.device_id
             WHERE {$whereSql}
             ORDER BY l.id DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $dataStmt->bindValue($k, $v);
        }
        $dataStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $dataStmt->execute();

        $items = [];
        foreach ($dataStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'eventType' => $row['event_type'],
                'severity' => $row['severity'],
                'result' => $row['result'],
                'actorType' => $row['actor_type'],
                'actorUserId' => $row['actor_user_id'] !== null ? (int) $row['actor_user_id'] : null,
                'deviceId' => $row['device_id'] !== null ? (int) $row['device_id'] : null,
                'deviceUid' => $row['device_uid'],
                'deviceName' => $row['device_name'],
                'relatedEntityType' => $row['related_entity_type'],
                'relatedEntityId' => $row['related_entity_id'],
                'ipAddress' => $row['ip_address'],
                'message' => $row['safe_message'],
                'details' => $row['details_json'] ? json_decode((string) $row['details_json'], true) : null,
                'createdAt' => $row['created_at'],
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Deletes logs older than the configured retention period.
     */
    public function pruneExpiredLogs(int $retentionDays): int
    {
        $days = max(7, min(3650, $retentionDays));
        $stmtA = $this->pdo->prepare(
            "DELETE FROM integration_audit_logs WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL :days DAY)"
        );
        $stmtA->bindValue(':days', $days, PDO::PARAM_INT);
        $stmtA->execute();
        $deleted = $stmtA->rowCount();

        $stmtS = $this->pdo->prepare(
            "DELETE FROM integration_sync_logs WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL :days DAY)"
        );
        $stmtS->bindValue(':days', $days, PDO::PARAM_INT);
        $stmtS->execute();

        return $deleted + $stmtS->rowCount();
    }
}
