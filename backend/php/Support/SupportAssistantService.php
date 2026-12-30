<?php
declare(strict_types=1);

namespace Denavand\Support;

use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Persistent server-side settings manager for DENAVAND Floating Support Assistant.
 *
 * SECURITY GUARANTEES:
 *  - Parameterized PDO queries only.
 *  - Strict sanitization of text, colors, numeric bounds, and clickable URLs (blocks javascript:/data:).
 *  - Public endpoint receives ONLY `published_config`, never `draft_config` or admin metadata.
 */
final class SupportAssistantService
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Public-safe published configuration for storefront visitors.
     *
     * @return array<string, mixed>
     */
    public function getPublicConfig(): array
    {
        $stmt = $this->pdo->query(
            'SELECT published_config, version, published_at
             FROM support_assistant_settings
             WHERE id = 1
             LIMIT 1'
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['config' => $this->defaultConfig(), 'version' => 0, 'publishedAt' => null];
        }

        $decoded = json_decode((string) $row['published_config'], true);
        return [
            'config' => $this->sanitizeConfig(is_array($decoded) ? $decoded : []),
            'version' => (int) $row['version'],
            'publishedAt' => $row['published_at'],
        ];
    }

    /**
     * Admin view returning both draft and published configuration + metadata.
     *
     * @return array<string, mixed>
     */
    public function getAdminState(): array
    {
        $stmt = $this->pdo->query(
            'SELECT draft_config, published_config, is_published, version, published_at, updated_at
             FROM support_assistant_settings
             WHERE id = 1
             LIMIT 1'
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $defaults = $this->defaultConfig();
            return [
                'draftConfig' => $defaults,
                'publishedConfig' => $defaults,
                'isPublished' => false,
                'version' => 0,
                'publishedAt' => null,
                'updatedAt' => null,
            ];
        }

        return [
            'draftConfig' => $this->sanitizeConfig(json_decode((string) $row['draft_config'], true) ?: []),
            'publishedConfig' => $this->sanitizeConfig(json_decode((string) $row['published_config'], true) ?: []),
            'isPublished' => (bool) $row['is_published'],
            'version' => (int) $row['version'],
            'publishedAt' => $row['published_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }

    /**
     * Saves draft and optionally publishes atomically.
     *
     * @param array<string, mixed> $rawConfig
     * @return array<string, mixed>
     */
    public function saveConfig(array $rawConfig, bool $publish, ?int $actorUserId, ?string $ip): array
    {
        $clean = $this->sanitizeConfig($rawConfig);
        $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->pdo->beginTransaction();
        try {
            $currentStmt = $this->pdo->query(
                'SELECT version, published_config, is_published
                 FROM support_assistant_settings
                 WHERE id = 1
                 FOR UPDATE'
            );
            $existing = $currentStmt->fetch(PDO::FETCH_ASSOC);
            $nextVersion = $existing ? ((int) $existing['version'] + ($publish ? 1 : 0)) : 1;

            if (!$existing) {
                $publishedJson = $publish ? $encoded : json_encode($this->defaultConfig(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $ins = $this->pdo->prepare(
                    'INSERT INTO support_assistant_settings
                        (id, draft_config, published_config, is_published, version, published_at, updated_by)
                     VALUES
                        (1, :draft, :published, :is_pub, :ver, :pub_at, :actor)'
                );
                $ins->execute([
                    ':draft' => $encoded,
                    ':published' => $publishedJson,
                    ':is_pub' => $publish ? 1 : 0,
                    ':ver' => $nextVersion,
                    ':pub_at' => $publish ? date('Y-m-d H:i:s') : null,
                    ':actor' => $actorUserId,
                ]);
            } elseif ($publish) {
                $upd = $this->pdo->prepare(
                    'UPDATE support_assistant_settings
                     SET draft_config = :draft,
                         published_config = :published,
                         is_published = 1,
                         version = :ver,
                         published_at = NOW(),
                         updated_by = :actor
                     WHERE id = 1'
                );
                $upd->execute([
                    ':draft' => $encoded,
                    ':published' => $encoded,
                    ':ver' => $nextVersion,
                    ':actor' => $actorUserId,
                ]);
            } else {
                $upd = $this->pdo->prepare(
                    'UPDATE support_assistant_settings
                     SET draft_config = :draft,
                         updated_by = :actor
                     WHERE id = 1'
                );
                $upd->execute([
                    ':draft' => $encoded,
                    ':actor' => $actorUserId,
                ]);
            }

            $audit = $this->pdo->prepare(
                'INSERT INTO support_assistant_audit_logs (actor_user_id, action, version, ip_address)
                 VALUES (:actor, :action, :ver, :ip)'
            );
            $audit->execute([
                ':actor' => $actorUserId,
                ':action' => $publish ? 'published' : 'saved_draft',
                ':ver' => $nextVersion,
                ':ip' => $ip ? substr($ip, 0, 45) : null,
            ]);

            $this->pdo->commit();
            return $this->getAdminState();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function sanitizeConfig(array $raw): array
    {
        $def = $this->defaultConfig();
        $gen = is_array($raw['general'] ?? null) ? $raw['general'] : [];
        $pages = is_array($gen['pages'] ?? null) ? $gen['pages'] : [];
        $content = is_array($raw['content'] ?? null) ? $raw['content'] : [];
        $app = is_array($raw['appearance'] ?? null) ? $raw['appearance'] : [];
        $sp = is_array($raw['supportPage'] ?? null) ? $raw['supportPage'] : [];
        $phone = is_array($sp['phone'] ?? null) ? $sp['phone'] : [];
        $tg = is_array($sp['telegram'] ?? null) ? $sp['telegram'] : [];

        $afterDismiss = in_array(($gen['afterDismiss'] ?? ''), ['icon_only', 'hide_bubble_until_next_page', 'hide_until_next_visit'], true)
            ? $gen['afterDismiss']
            : 'icon_only';

        $position = in_array(($app['position'] ?? ''), ['bottom-left', 'bottom-right'], true)
            ? $app['position']
            : 'bottom-left';

        $shadowLevel = in_array(($app['shadowLevel'] ?? ''), ['none', 'soft', 'medium', 'strong'], true)
            ? $app['shadowLevel']
            : 'medium';

        $iconKey = in_array(($content['iconKey'] ?? ''), ['messageCircle', 'headset', 'lifeBuoy', 'send', 'phone'], true)
            ? $content['iconKey']
            : 'messageCircle';

        $customMethods = [];
        foreach (is_array($sp['customMethods'] ?? null) ? $sp['customMethods'] : [] as $idx => $item) {
            if (!is_array($item) || count($customMethods) >= 12) {
                continue;
            }
            $label = $this->cleanText((string) ($item['label'] ?? ''), 80);
            if ($label === '') {
                continue;
            }
            $url = $this->cleanSafeUrl((string) ($item['url'] ?? ''), allowTel: true, allowMailto: true);
            $rawValue = $this->cleanText((string) ($item['value'] ?? ''), 160);
            $customMethods[] = [
                'id' => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($item['id'] ?? "cm-{$idx}")) ?: "cm-{$idx}",
                'enabled' => !empty($item['enabled']),
                'label' => $label,
                'value' => $rawValue,
                'url' => $url,
                'description' => $this->cleanText((string) ($item['description'] ?? ''), 240),
                'icon' => in_array(($item['icon'] ?? ''), ['messageCircle', 'phone', 'send', 'instagram', 'externalLink', 'headset'], true)
                    ? $item['icon']
                    : 'messageCircle',
                'allowCopy' => !array_key_exists('allowCopy', $item) || !empty($item['allowCopy']),
            ];
        }

        return [
            'general' => [
                'enabled' => array_key_exists('enabled', $gen) ? (bool) $gen['enabled'] : true,
                'pages' => [
                    'home' => array_key_exists('home', $pages) ? (bool) $pages['home'] : true,
                    'shop' => array_key_exists('shop', $pages) ? (bool) $pages['shop'] : true,
                    'category' => array_key_exists('category', $pages) ? (bool) $pages['category'] : true,
                    'product' => array_key_exists('product', $pages) ? (bool) $pages['product'] : true,
                    'other' => !empty($pages['other']),
                ],
                'showOnDesktop' => array_key_exists('showOnDesktop', $gen) ? (bool) $gen['showOnDesktop'] : true,
                'showOnMobile' => array_key_exists('showOnMobile', $gen) ? (bool) $gen['showOnMobile'] : true,
                'initialDelaySeconds' => $this->clampInt($gen['initialDelaySeconds'] ?? 8, 1, 300),
                'displayDurationSeconds' => $this->clampInt($gen['displayDurationSeconds'] ?? 7, 2, 60),
                'repeatIntervalSeconds' => $this->clampInt($gen['repeatIntervalSeconds'] ?? 60, 15, 1800),
                'maxShowsPerSession' => $this->clampInt($gen['maxShowsPerSession'] ?? 3, 1, 20),
                'allowManualDismiss' => array_key_exists('allowManualDismiss', $gen) ? (bool) $gen['allowManualDismiss'] : true,
                'afterDismiss' => $afterDismiss,
            ],
            'content' => [
                'homeTitle' => $this->cleanText((string) ($content['homeTitle'] ?? $def['content']['homeTitle']), 90),
                'homeMessage' => $this->cleanText((string) ($content['homeMessage'] ?? $def['content']['homeMessage']), 220),
                'productTitle' => $this->cleanText((string) ($content['productTitle'] ?? $def['content']['productTitle']), 90),
                'productMessage' => $this->cleanText((string) ($content['productMessage'] ?? $def['content']['productMessage']), 220),
                'iconKey' => $iconKey,
                'iconAriaLabel' => $this->cleanText((string) ($content['iconAriaLabel'] ?? $def['content']['iconAriaLabel']), 120),
            ],
            'appearance' => [
                'position' => $position,
                'offsetX' => $this->clampInt($app['offsetX'] ?? 20, 8, 80),
                'offsetY' => $this->clampInt($app['offsetY'] ?? 20, 8, 120),
                'iconSize' => $this->clampInt($app['iconSize'] ?? 56, 42, 78),
                'useThemeColors' => array_key_exists('useThemeColors', $app) ? (bool) $app['useThemeColors'] : true,
                'iconBg' => $this->cleanColor((string) ($app['iconBg'] ?? '#c9a96e'), '#c9a96e'),
                'iconColor' => $this->cleanColor((string) ($app['iconColor'] ?? '#111111'), '#111111'),
                'bubbleBg' => $this->cleanColor((string) ($app['bubbleBg'] ?? '#1a1a1d'), '#1a1a1d'),
                'bubbleTitleColor' => $this->cleanColor((string) ($app['bubbleTitleColor'] ?? '#f5f2eb'), '#f5f2eb'),
                'bubbleTextColor' => $this->cleanColor((string) ($app['bubbleTextColor'] ?? '#c8c4bc'), '#c8c4bc'),
                'bubbleBorderColor' => $this->cleanColor((string) ($app['bubbleBorderColor'] ?? '#35353a'), '#35353a'),
                'borderWidth' => $this->clampInt($app['borderWidth'] ?? 1, 0, 4),
                'borderRadius' => $this->clampInt($app['borderRadius'] ?? 12, 0, 28),
                'shadowLevel' => $shadowLevel,
                'fontSize' => $this->clampInt($app['fontSize'] ?? 13, 11, 18),
                'maxWidth' => $this->clampInt($app['maxWidth'] ?? 290, 200, 420),
                'padding' => $this->clampInt($app['padding'] ?? 14, 8, 28),
            ],
            'supportPage' => [
                'title' => $this->cleanText((string) ($sp['title'] ?? $def['supportPage']['title']), 120),
                'subtitle' => $this->cleanText((string) ($sp['subtitle'] ?? $def['supportPage']['subtitle']), 280),
                'intro' => $this->cleanText((string) ($sp['intro'] ?? $def['supportPage']['intro']), 500),
                'workingHours' => $this->cleanText((string) ($sp['workingHours'] ?? ''), 160),
                'phone' => [
                    'enabled' => array_key_exists('enabled', $phone) ? (bool) $phone['enabled'] : true,
                    'label' => $this->cleanText((string) ($phone['label'] ?? 'تلفن پشتیبانی'), 80),
                    'value' => $this->cleanPhone((string) ($phone['value'] ?? '')),
                    'description' => $this->cleanText((string) ($phone['description'] ?? ''), 240),
                ],
                'telegram' => [
                    'enabled' => array_key_exists('enabled', $tg) ? (bool) $tg['enabled'] : true,
                    'label' => $this->cleanText((string) ($tg['label'] ?? 'تلگرام پشتیبانی'), 80),
                    'id' => $this->cleanText((string) ($tg['id'] ?? ''), 80),
                    'url' => $this->cleanSafeUrl((string) ($tg['url'] ?? ''), allowTel: false, allowMailto: false),
                    'description' => $this->cleanText((string) ($tg['description'] ?? ''), 240),
                ],
                'customMethods' => $customMethods,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultConfig(): array
    {
        return [
            'general' => [
                'enabled' => true,
                'pages' => ['home' => true, 'shop' => true, 'category' => true, 'product' => true, 'other' => false],
                'showOnDesktop' => true,
                'showOnMobile' => true,
                'initialDelaySeconds' => 8,
                'displayDurationSeconds' => 7,
                'repeatIntervalSeconds' => 60,
                'maxShowsPerSession' => 3,
                'allowManualDismiss' => true,
                'afterDismiss' => 'icon_only',
            ],
            'content' => [
                'homeTitle' => 'نیاز به راهنمایی یا ساخت سفارشی؟',
                'homeMessage' => 'محصول مورد نظرتون رو پیدا نکردید؟ به ما بگید تا براتون بسازیم!',
                'productTitle' => 'سوال درباره این محصول',
                'productMessage' => 'سوالی در رابطه با این محصول دارید؟ به پشتیبانی پیام بدید.',
                'iconKey' => 'messageCircle',
                'iconAriaLabel' => 'باز کردن صفحه پشتیبانی دِناوند',
            ],
            'appearance' => [
                'position' => 'bottom-left',
                'offsetX' => 20,
                'offsetY' => 20,
                'iconSize' => 56,
                'useThemeColors' => true,
                'iconBg' => '#c9a96e',
                'iconColor' => '#111111',
                'bubbleBg' => '#1a1a1d',
                'bubbleTitleColor' => '#f5f2eb',
                'bubbleTextColor' => '#c8c4bc',
                'bubbleBorderColor' => '#35353a',
                'borderWidth' => 1,
                'borderRadius' => 12,
                'shadowLevel' => 'medium',
                'fontSize' => 13,
                'maxWidth' => 290,
                'padding' => 14,
            ],
            'supportPage' => [
                'title' => 'پشتیبانی و ارتباط با دِناوند',
                'subtitle' => 'تیم دِناوند آماده پاسخگویی به سوالات شما درباره محصولات، سفارش‌های سفارشی و پیگیری خرید است.',
                'intro' => 'از طریق راه‌های ارتباطی زیر می‌توانید مستقیم با کارگاه و پشتیبانی دِناوند در تماس باشید.',
                'workingHours' => '',
                'phone' => ['enabled' => true, 'label' => 'تلفن پشتیبانی', 'value' => '', 'description' => ''],
                'telegram' => ['enabled' => true, 'label' => 'تلگرام پشتیبانی', 'id' => '', 'url' => '', 'description' => ''],
                'customMethods' => [],
            ],
        ];
    }

    private function clampInt(mixed $val, int $min, int $max): int
    {
        $n = (int) $val;
        return max($min, min($max, $n));
    }

    private function cleanText(string $raw, int $maxLen): string
    {
        return mb_substr(trim(strip_tags($raw)), 0, $maxLen, 'UTF-8');
    }

    private function cleanPhone(string $raw): string
    {
        $clean = preg_replace('/[^0-9+\-\s()]/', '', trim($raw)) ?? '';
        return mb_substr($clean, 0, 32, 'UTF-8');
    }

    private function cleanColor(string $raw, string $fallback): string
    {
        $trimmed = trim($raw);
        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $trimmed) === 1 ? $trimmed : $fallback;
    }

    private function cleanSafeUrl(string $raw, bool $allowTel, bool $allowMailto): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
            return $trimmed;
        }
        $lower = strtolower($trimmed);
        if ($allowTel && str_starts_with($lower, 'tel:')) {
            $digits = preg_replace('/[^0-9+]/', '', substr($trimmed, 4)) ?? '';
            return $digits !== '' ? 'tel:' . $digits : '';
        }
        if ($allowMailto && str_starts_with($lower, 'mailto:')) {
            $email = filter_var(substr($trimmed, 7), FILTER_VALIDATE_EMAIL);
            return $email ? 'mailto:' . $email : '';
        }
        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('آدرس لینک معتبر نیست.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['https', 'http'], true) || empty($parts['host'])) {
            return '';
        }
        return $trimmed;
    }
}
