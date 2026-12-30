<?php
declare(strict_types=1);

namespace Denavand\Catalog;

use RuntimeException;

final class MediaStorageService
{
    public function __construct(private string $uploadDirectory, private string $publicBasePath = '/uploads/products') {}

    public function storeDataUrl(string $dataUrl): string
    {
        $this->validateConfiguration();
        if (strlen($dataUrl) > 7_000_000) throw new RuntimeException('حجم تصویر بیش از حد مجاز است.', 413);
        if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $match)) {
            throw new RuntimeException('فرمت تصویر پشتیبانی نمی‌شود.', 422);
        }
        $bytes = base64_decode(preg_replace('/\s+/', '', $match[2]) ?? '', true);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 5_000_000) {
            throw new RuntimeException('حجم یا محتوای تصویر معتبر نیست.', 413);
        }
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || empty($info['mime']) || (int)($info[0] ?? 0) < 1 || (int)($info[1] ?? 0) < 1
            || (int)$info[0] > 8000 || (int)$info[1] > 8000) {
            throw new RuntimeException('فایل ارسالی تصویر معتبر نیست.', 422);
        }
        $mime = strtolower((string)$info['mime']);
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException('فقط تصاویر JPEG، PNG و WebP پذیرفته می‌شوند.', 422),
        };
        if ($mime !== strtolower((string)$match[1])) throw new RuntimeException('نوع واقعی فایل با محتوای اعلام‌شده یکسان نیست.', 422);

        $directory = realpath($this->uploadDirectory);
        if ($directory === false || !is_dir($directory) || !is_writable($directory) || is_link($this->uploadDirectory)) {
            throw new RuntimeException('مسیر ذخیره‌سازی تصاویر محصول پیکربندی یا قابل نوشتن نیست.', 503);
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
        $target = $directory . DIRECTORY_SEPARATOR . $filename;
        $written = file_put_contents($target, $bytes, LOCK_EX);
        if ($written !== strlen($bytes)) {
            if (is_file($target)) @unlink($target);
            throw new RuntimeException('ذخیره تصویر روی سرور انجام نشد.', 503);
        }
        @chmod($target, 0644);
        return rtrim($this->publicBasePath, '/') . '/' . $filename;
    }

    private function validateConfiguration(): void
    {
        if ($this->uploadDirectory === '' || !str_starts_with($this->uploadDirectory, DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('مسیر عمومی آپلود تصاویر در تنظیمات سرور تعریف نشده است.', 503);
        }
        if (!str_starts_with($this->publicBasePath, '/') || str_starts_with($this->publicBasePath, '//')
            || str_contains($this->publicBasePath, '..')) {
            throw new RuntimeException('مسیر عمومی تصاویر معتبر نیست.', 503);
        }
        if (!is_dir($this->uploadDirectory)) {
            if (!@mkdir($this->uploadDirectory, 0755, true) && !is_dir($this->uploadDirectory)) {
                throw new RuntimeException('ساخت مسیر ذخیره‌سازی تصاویر ممکن نیست.', 503);
            }
        }
        $guard = rtrim($this->uploadDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($guard)) {
            $rules = "Options -Indexes\\n<FilesMatch \"\\\\.(php|phtml|phar|php[0-9]*)$\">\\nRequire all denied\\n</FilesMatch>\\n";
            if (file_put_contents($guard, $rules, LOCK_EX) === false) {
                throw new RuntimeException('امکان ایمن‌سازی مسیر آپلود تصاویر وجود ندارد.', 503);
            }
        }
        $index = rtrim($this->uploadDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_file($index)) file_put_contents($index, '', LOCK_EX);
    }
}
