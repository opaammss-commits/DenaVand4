<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Authenticated, path-traversal-safe file transfer vault stored OUTSIDE public_html.
 * Supports product images, PDF production docs, and approved DXF files.
 * Blocks executable uploads (PHP, HTML, SVG, JS, EXE, etc.).
 */
final class FileVaultService
{
    /** @var array<string, array<int, string>> */
    private const MIME_ALLOWLIST = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'dxf' => ['application/dxf', 'image/vnd.dxf', 'text/plain', 'application/octet-stream'],
    ];

    private string $storageDir;

    public function __construct(
        private PDO $pdo,
        private SettingsRepository $settings,
        private AuditLogger $audit,
        ?string $storageDir = null
    ) {
        $rawDir = $storageDir ?? (string) (getenv('DENAVAND_LASERCALC_STORAGE_DIR') ?: '');
        $this->storageDir = rtrim($rawDir, '/\\');
    }

    /**
     * @param array{name: string, tmp_name: string, error: int, size: int} $uploadedFile
     * @return array<string, mixed>
     */
    public function storeUpload(
        array $uploadedFile,
        string $entityType,
        ?string $entityId,
        ?int $deviceId,
        ?int $userId,
        ?string $ip
    ): array {
        $cfg = $this->settings->getSettings();
        if (!$cfg['syncFilesEnabled']) {
            throw new RuntimeException('انتقال فایل در تنظیمات اتصال غیرفعال است.', 403);
        }

        if ($this->storageDir === '') {
            throw new RuntimeException('مسیر ذخیره‌سازی امن (DENAVAND_LASERCALC_STORAGE_DIR) روی سرور پیکربندی نشده است.', 503);
        }

        $baseDir = $this->ensurePrivateBaseDirectory();

        if (!in_array($entityType, ['product', 'order', 'workshop'], true)) {
            throw new InvalidArgumentException('نوع موجودیت مرتبط با فایل نامعتبر است.');
        }

        if (($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('دریافت فایل با خطا مواجه شد.');
        }

        $tmpPath = (string) ($uploadedFile['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath) || !is_uploaded_file($tmpPath)) {
            throw new InvalidArgumentException('فایل آپلودشده نامعتبر است.');
        }

        $maxBytes = max(1, (int) $cfg['maxFileSizeMb']) * 1024 * 1024;
        $sizeBytes = (int) ($uploadedFile['size'] ?? 0);
        if ($sizeBytes <= 0 || $sizeBytes > $maxBytes) {
            throw new InvalidArgumentException('حجم فایل خارج از محدوده مجاز است.');
        }

        $origName = basename((string) ($uploadedFile['name'] ?? 'file'));
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedExt = is_array($cfg['allowedFileTypes']) ? $cfg['allowedFileTypes'] : [];

        if ($ext === '' || !isset(self::MIME_ALLOWLIST[$ext]) || !in_array($ext, $allowedExt, true)) {
            throw new InvalidArgumentException('پسوند فایل مجاز نیست.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) ($finfo->file($tmpPath) ?: 'application/octet-stream');
        if (!in_array($detectedMime, self::MIME_ALLOWLIST[$ext], true)) {
            throw new InvalidArgumentException('نوع واقعی محتوای فایل با پسوند آن همخوانی ندارد.');
        }

        if ($ext === 'dxf') {
            $sample = (string) file_get_contents($tmpPath, false, null, 0, 2048);
            if ($sample === '' || (!str_contains($sample, 'SECTION') && !str_contains($sample, 'HEADER') && !str_contains($sample, 'ENTITIES'))) {
                throw new InvalidArgumentException('ساختار فایل DXF معتبر تشخیص داده نشد.');
            }
        }

        $fileUid = SecurityHelper::generateUid('lcfile');
        $storedName = bin2hex(random_bytes(20)) . '.' . $ext;
        $targetPath = $this->resolveConfinedPath($baseDir, $storedName);
        $sha256 = (string) hash_file('sha256', $tmpPath);

        if (!move_uploaded_file($tmpPath, $targetPath)) {
            throw new RuntimeException('ذخیره‌سازی فایل روی سرور انجام نشد.');
        }
        @chmod($targetPath, 0640);

        $safeOrigName = SecurityHelper::safeTruncate(preg_replace('/[^\p{L}\p{N}._\- ]/u', '_', $origName) ?? 'file', 180);

        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_files
             (file_uid, device_id, uploaded_by_user_id, entity_type, entity_id, original_name, stored_name, extension, mime_type, size_bytes, sha256_hash, is_private)
             VALUES
             (:uid, :device_id, :user_id, :entity_type, :entity_id, :orig_name, :stored_name, :ext, :mime, :size, :sha256, 1)'
        );
        $stmt->execute([
            ':uid' => $fileUid,
            ':device_id' => $deviceId,
            ':user_id' => $userId,
            ':entity_type' => $entityType,
            ':entity_id' => $entityId !== null ? SecurityHelper::safeTruncate($entityId, 64) : null,
            ':orig_name' => $safeOrigName,
            ':stored_name' => $storedName,
            ':ext' => $ext,
            ':mime' => $detectedMime,
            ':size' => $sizeBytes,
            ':sha256' => $sha256,
        ]);

        $this->audit->logAudit(
            'file.uploaded',
            'فایل جدید با موفقیت در مخزن امن ذخیره شد.',
            'info',
            'success',
            $deviceId !== null ? 'device' : 'admin',
            $userId,
            $deviceId,
            $entityType,
            $entityId,
            $ip,
            null,
            ['fileUid' => $fileUid, 'ext' => $ext, 'sizeBytes' => $sizeBytes]
        );

        return [
            'fileUid' => $fileUid,
            'entityType' => $entityType,
            'entityId' => $entityId,
            'originalName' => $safeOrigName,
            'extension' => $ext,
            'mimeType' => $detectedMime,
            'sizeBytes' => $sizeBytes,
            'sha256' => $sha256,
        ];
    }

    /**
     * Resolves an authenticated file record for safe streaming download.
     *
     * @return array{absolutePath: string, originalName: string, mimeType: string, sizeBytes: int, fileUid: string}
     */
    public function resolveDownload(string $fileUid, ?int $deviceId, ?int $userId, ?string $ip): array
    {
        $cleanUid = trim($fileUid);
        if (!preg_match('/^lcfile_[a-f0-9]{24}$/', $cleanUid)) {
            throw new InvalidArgumentException('شناسه فایل نامعتبر است.');
        }

        if ($this->storageDir === '') {
            throw new RuntimeException('مسیر ذخیره‌سازی امن فایل پیکربندی نشده است.', 503);
        }

        // File UIDs are unguessable, but are not authorization. A device may only
        // download files that were uploaded by that same device.
        if ($deviceId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM integration_files WHERE file_uid = :uid AND device_id = :device_id AND is_private = 1 LIMIT 1'
            );
            $stmt->execute([':uid' => $cleanUid, ':device_id' => $deviceId]);
        } elseif ($userId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM integration_files WHERE file_uid = :uid AND uploaded_by_user_id = :user_id AND is_private = 1 LIMIT 1'
            );
            $stmt->execute([':uid' => $cleanUid, ':user_id' => $userId]);
        } else {
            throw new RuntimeException('دسترسی به فایل احراز هویت نشده است.', 403);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException('فایل مورد نظر یافت نشد.', 404);
        }

        $baseDir = $this->ensurePrivateBaseDirectory();
        $absPath = $this->resolveConfinedPath($baseDir, (string) $row['stored_name']);
        if (!is_file($absPath) || !is_readable($absPath)) {
            throw new RuntimeException('محتوای فایل روی سرور در دسترس نیست.', 404);
        }

        $this->audit->logAudit(
            'file.downloaded',
            'فایل از مخزن امن دریافت شد.',
            'info',
            'success',
            $deviceId !== null ? 'device' : 'admin',
            $userId,
            $deviceId,
            (string) $row['entity_type'],
            $row['entity_id'] !== null ? (string) $row['entity_id'] : null,
            $ip,
            null,
            ['fileUid' => $cleanUid]
        );

        return [
            'absolutePath' => $absPath,
            'originalName' => (string) $row['original_name'],
            'mimeType' => (string) $row['mime_type'],
            'sizeBytes' => (int) $row['size_bytes'],
            'fileUid' => $cleanUid,
        ];
    }

    private function ensurePrivateBaseDirectory(): string
    {
        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0750, true) && !is_dir($this->storageDir)) {
            throw new RuntimeException('امکان ایجاد یا دسترسی به مسیر امن فایل‌ها وجود ندارد.');
        }

        $realBase = realpath($this->storageDir);
        if ($realBase === false) {
            throw new RuntimeException('مسیر مخزن امن فایل‌ها معتبر نیست.');
        }

        // Prevent accidental placement inside current document root when DOCUMENT_ROOT is set.
        $docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($docRoot !== false && ($realBase === $docRoot || str_starts_with($realBase . DIRECTORY_SEPARATOR, $docRoot . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('مسیر ذخیره‌سازی فایل‌ها باید خارج از Document Root عمومی وب قرار گیرد.', 503);
        }

        return $realBase;
    }

    private function resolveConfinedPath(string $realBase, string $storedName): string
    {
        if (!preg_match('/^[a-f0-9]{40}\.(jpg|jpeg|png|webp|pdf|dxf)$/', $storedName)) {
            throw new InvalidArgumentException('نام ذخیره‌سازی فایل نامعتبر است.');
        }

        $candidate = $realBase . DIRECTORY_SEPARATOR . $storedName;
        $prefix = $realBase . DIRECTORY_SEPARATOR;
        if (!str_starts_with($candidate, $prefix)) {
            throw new RuntimeException('دسترسی خارج از محدوده مخزن فایل‌ها مسدود شد.', 403);
        }

        return $candidate;
    }
}
