<?php
declare(strict_types=1);

namespace Denavand\\Http;

use Denavand\\Auth\\OwnerBootstrapService;
use RuntimeException;
use Throwable;

final class OwnerBootstrapController
{
    public function __construct(private OwnerBootstrapService $service, private string $baseUrl, private string $tokenHash) {}

    public function create(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            Router::json(405, ['ok'=>false,'message'=>'روش درخواست معتبر نیست.']);
            return;
        }
        $origin = rtrim((string)($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
        if ($origin === '' || !hash_equals(rtrim($this->baseUrl, '/'), $origin)) {
            Router::json(403, ['ok'=>false,'message'=>'مبدأ درخواست معتبر نیست.']);
            return;
        }
        $raw = file_get_contents('php://input');
        $body = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true) : null;
        if (!is_array($body)) {
            Router::json(400, ['ok'=>false,'message'=>'درخواست نامعتبر است.']);
            return;
        }
        try {
            $this->service->create(
                (string)($body['bootstrapToken'] ?? ''),
                $this->tokenHash,
                (string)($body['mobile'] ?? ''),
                (string)($body['password'] ?? ''),
                isset($body['displayName']) ? (string)$body['displayName'] : null
            );
            Router::json(201, ['ok'=>true,'message'=>'حساب Owner ساخته شد. اکنون ورود مدیر فقط با تأیید پیامکی ممکن است.']);
        } catch (Throwable $e) {
            $status = (int)$e->getCode();
            if ($status < 400 || $status > 599) $status = 500;
            Router::json($status, ['ok'=>false,'message'=>$status >= 500 ? 'راه‌اندازی انجام نشد.' : $e->getMessage()]);
        }
    }
}
