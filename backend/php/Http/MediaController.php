<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Auth\AuthMiddleware;
use Denavand\Catalog\MediaStorageService;
use RuntimeException;
use Throwable;

final class MediaController
{
    public function __construct(private MediaStorageService $media, private AuthMiddleware $auth) {}

    public function uploadProductImage(): void
    {
        $this->auth->verifySameOrigin();
        $this->auth->requireAdminPermission('products.manage');
        try {
            $raw = file_get_contents('php://input');
            if (!is_string($raw) || strlen($raw) > 7_100_000) throw new RuntimeException('درخواست تصویر بیش از حد مجاز است.', 413);
            $body = json_decode($raw, true);
            if (!is_array($body) || !is_string($body['dataUrl'] ?? null)) {
                throw new RuntimeException('محتوای تصویر معتبر نیست.', 422);
            }
            $url = $this->media->storeDataUrl($body['dataUrl']);
            Router::json(201, ['ok' => true, 'url' => $url]);
        } catch (Throwable $e) {
            $status = (int)$e->getCode();
            if ($status < 400 || $status > 599) $status = 500;
            Router::json($status, [
                'ok' => false,
                'message' => $status >= 500 ? 'ذخیره تصویر روی سرور انجام نشد.' : $e->getMessage()
            ]);
        }
    }
}
