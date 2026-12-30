<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use PDO;
use RuntimeException;

/**
 * Shared-hosting DB-backed rate limiter (MySQL/MariaDB, zero Redis dependency).
 */
final class RateLimiter
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Increments the counter for the bucket and throws RuntimeException(429) when exceeded.
     */
    public function enforce(string $scope, string $identifier, int $maxHits, int $windowSeconds): void
    {
        $bucketKey = hash('sha256', $scope . '|' . $identifier);
        $now = time();
        $windowStartTs = $now - ($now % max(1, $windowSeconds));
        $windowStart = gmdate('Y-m-d H:i:s', $windowStartTs);

        // Opportunistic pruning of old buckets (~2% of calls).
        if (random_int(1, 50) === 1) {
            $prune = $this->pdo->prepare('DELETE FROM integration_rate_limits WHERE window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
            $prune->execute();
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_rate_limits (bucket_key, window_start, hit_count)
             VALUES (:bucket_key, :window_start, 1)
             ON DUPLICATE KEY UPDATE
               hit_count = IF(window_start = VALUES(window_start), hit_count + 1, 1),
               window_start = VALUES(window_start)'
        );
        $stmt->execute([
            ':bucket_key' => $bucketKey,
            ':window_start' => $windowStart,
        ]);

        $check = $this->pdo->prepare('SELECT hit_count FROM integration_rate_limits WHERE bucket_key = :bucket_key LIMIT 1');
        $check->execute([':bucket_key' => $bucketKey]);
        $hits = (int) ($check->fetchColumn() ?: 0);

        if ($hits > $maxHits) {
            throw new RuntimeException('تعداد درخواست‌ها بیش از حد مجاز است. لطفاً کمی بعد دوباره تلاش کنید.', 429);
        }
    }
}
