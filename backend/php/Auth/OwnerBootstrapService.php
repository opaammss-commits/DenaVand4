<?php
declare(strict_types=1);

namespace Denavand\Auth;

use PDO;
use RuntimeException;
use Throwable;

final class OwnerBootstrapService
{
    public function __construct(private PDO $pdo) {}

    public function create(string $providedToken, string $configuredTokenHash, string $mobile, string $password, ?string $displayName): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $configuredTokenHash) || strlen($providedToken) < 32 || strlen($providedToken) > 256) {
            throw new RuntimeException('راه‌اندازی اولیه در سرور فعال نیست.', 404);
        }
        if (!hash_equals(strtolower($configuredTokenHash), hash('sha256', $providedToken))) {
            throw new RuntimeException('درخواست راه‌اندازی معتبر نیست.', 403);
        }
        $mobile = AuthService::normalizeMobile($mobile);
        if (strlen($password) < 12 || strlen($password) > 128 || !preg_match('/[A-Za-z\x{0600}-\x{06FF}]/u', $password) || !preg_match('/[0-9]/', $password)) {
            throw new RuntimeException('رمز عبور باید حداقل ۱۲ نویسه و ترکیبی از حروف و عدد باشد.', 422);
        }
        $lock = $this->pdo->query("SELECT GET_LOCK('denavand_owner_bootstrap_v1', 10)")->fetchColumn();
        if ((int)$lock !== 1) throw new RuntimeException('راه‌اندازی هم‌اکنون در حال انجام است؛ دوباره تلاش کنید.', 409);
        try {
            $this->pdo->beginTransaction();
            $count = (int)$this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($count !== 0) throw new RuntimeException('راه‌اندازی اولیه قبلاً انجام شده است.', 409);
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($hash)) throw new RuntimeException('ساخت رمز عبور امن انجام نشد.', 500);
            $stmt = $this->pdo->prepare("INSERT INTO users (mobile,password_hash,role,display_name,is_active) VALUES (?,?,'owner',?,1)");
            $name = trim((string)$displayName);
            $stmt->execute([$mobile, $hash, $name !== '' ? (function_exists('mb_substr') ? mb_substr($name, 0, 120, 'UTF-8') : substr($name, 0, 120)) : 'مدیر اصلی']);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('denavand_owner_bootstrap_v1')");
        }
    }
}
