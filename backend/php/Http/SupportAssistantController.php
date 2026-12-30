<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Support\SupportAssistantService;
use InvalidArgumentException;
use Throwable;

/**
 * REST Controller for DENAVAND Floating Support Assistant settings:
 *  - GET /api/settings/support-assistant          (public-safe published config only)
 *  - GET /api/admin/settings/support-assistant    (admin RBAC: `support_assistant.manage`)
 *  - PUT /api/admin/settings/support-assistant    (admin RBAC + CSRF/Origin verification)
 */
final class SupportAssistantController
{
    public function __construct(private SupportAssistantService $service)
    {
    }

    public function publicShow(): void
    {
        try {
            $this->sendJson(200, ['ok' => true] + $this->service->getPublicConfig());
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در دریافت تنظیمات پشتیبانی.']);
        }
    }

    /**
     * @param callable(): array{userId: int, ip: ?string} $requireAdminRbac
     */
    public function adminShow(callable $requireAdminRbac): void
    {
        $requireAdminRbac();
        try {
            $this->sendJson(200, ['ok' => true] + $this->service->getAdminState());
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در دریافت تنظیمات مدیریتی دستیار پشتیبانی.']);
        }
    }

    /**
     * @param callable(): array{userId: int, ip: ?string} $requireAdminRbac
     * @param callable(): void $verifyCsrfOrigin
     */
    public function adminUpdate(callable $requireAdminRbac, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminRbac();

        try {
            $body = $this->readJsonBody();
            $config = is_array($body['config'] ?? null) ? $body['config'] : $body;
            $publish = !empty($body['publish']);

            $state = $this->service->saveConfig($config, $publish, $actor['userId'], $actor['ip']);
            $this->sendJson(200, [
                'ok' => true,
                'message' => $publish
                    ? 'تنظیمات دستیار شناور و پشتیبانی با موفقیت منتشر شد.'
                    : 'پیش‌نویس تنظیمات با موفقیت ذخیره شد.',
            ] + $state);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطای داخلی سرور هنگام ذخیره تنظیمات پشتیبانی.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('بدنه درخواست باید JSON معتبر باشد.');
        }
        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendJson(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
}
