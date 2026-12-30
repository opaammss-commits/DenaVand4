-- ============================================================================
-- DENAVAND — Floating Support Assistant & Support Page Settings Schema
-- Compatible with MySQL 8.0+ / MariaDB 10.6+ (InnoDB, utf8mb4)
--
-- Source of truth for both storefront widget and dedicated /pages/support.html.
-- Public API returns ONLY `published_config`. Never expose `draft_config`.
-- No fake phone numbers or example contact IDs are seeded here.
-- ============================================================================

CREATE TABLE IF NOT EXISTS support_assistant_settings (
  id TINYINT UNSIGNED NOT NULL,
  draft_config JSON NOT NULL,
  published_config JSON NOT NULL,
  is_published TINYINT(1) NOT NULL DEFAULT 0,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  published_at DATETIME NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT chk_support_settings_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS support_assistant_audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_user_id BIGINT UNSIGNED NULL,
  action ENUM('saved_draft', 'published', 'restored_defaults') NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_support_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Optional safe initial singleton row (empty contact info — no invented credentials)
INSERT IGNORE INTO support_assistant_settings (id, draft_config, published_config, is_published, version)
VALUES (
  1,
  JSON_OBJECT(
    'general', JSON_OBJECT(
      'enabled', true,
      'pages', JSON_OBJECT('home', true, 'shop', true, 'category', true, 'product', true, 'other', false),
      'showOnDesktop', true,
      'showOnMobile', true,
      'initialDelaySeconds', 8,
      'displayDurationSeconds', 7,
      'repeatIntervalSeconds', 60,
      'maxShowsPerSession', 3,
      'allowManualDismiss', true,
      'afterDismiss', 'icon_only'
    ),
    'content', JSON_OBJECT(
      'homeTitle', 'نیاز به راهنمایی یا ساخت سفارشی؟',
      'homeMessage', 'محصول مورد نظرتون رو پیدا نکردید؟ به ما بگید تا براتون بسازیم!',
      'productTitle', 'سوال درباره این محصول',
      'productMessage', 'سوالی در رابطه با این محصول دارید؟ به پشتیبانی پیام بدید.',
      'iconKey', 'messageCircle',
      'iconAriaLabel', 'باز کردن صفحه پشتیبانی دِناوند'
    ),
    'appearance', JSON_OBJECT(
      'position', 'bottom-left',
      'offsetX', 20,
      'offsetY', 20,
      'iconSize', 56,
      'useThemeColors', true,
      'iconBg', '#c9a96e',
      'iconColor', '#111111',
      'bubbleBg', '#1a1a1d',
      'bubbleTitleColor', '#f5f2eb',
      'bubbleTextColor', '#c8c4bc',
      'bubbleBorderColor', '#35353a',
      'borderWidth', 1,
      'borderRadius', 12,
      'shadowLevel', 'medium',
      'fontSize', 13,
      'maxWidth', 290,
      'padding', 14
    ),
    'supportPage', JSON_OBJECT(
      'title', 'پشتیبانی و ارتباط با دِناوند',
      'subtitle', 'تیم دِناوند آماده پاسخگویی به سوالات شما درباره محصولات، سفارش‌های سفارشی و پیگیری خرید است.',
      'intro', 'از طریق راه‌های ارتباطی زیر می‌توانید مستقیم با کارگاه و پشتیبانی دِناوند در تماس باشید.',
      'workingHours', '',
      'phone', JSON_OBJECT('enabled', true, 'label', 'تلفن پشتیبانی', 'value', '', 'description', ''),
      'telegram', JSON_OBJECT('enabled', true, 'label', 'تلگرام پشتیبانی', 'id', '', 'url', '', 'description', ''),
      'customMethods', JSON_ARRAY()
    )
  ),
  JSON_OBJECT(
    'general', JSON_OBJECT(
      'enabled', true,
      'pages', JSON_OBJECT('home', true, 'shop', true, 'category', true, 'product', true, 'other', false),
      'showOnDesktop', true,
      'showOnMobile', true,
      'initialDelaySeconds', 8,
      'displayDurationSeconds', 7,
      'repeatIntervalSeconds', 60,
      'maxShowsPerSession', 3,
      'allowManualDismiss', true,
      'afterDismiss', 'icon_only'
    ),
    'content', JSON_OBJECT(
      'homeTitle', 'نیاز به راهنمایی یا ساخت سفارشی؟',
      'homeMessage', 'محصول مورد نظرتون رو پیدا نکردید؟ به ما بگید تا براتون بسازیم!',
      'productTitle', 'سوال درباره این محصول',
      'productMessage', 'سوالی در رابطه با این محصول دارید؟ به پشتیبانی پیام بدید.',
      'iconKey', 'messageCircle',
      'iconAriaLabel', 'باز کردن صفحه پشتیبانی دِناوند'
    ),
    'appearance', JSON_OBJECT(
      'position', 'bottom-left',
      'offsetX', 20,
      'offsetY', 20,
      'iconSize', 56,
      'useThemeColors', true,
      'iconBg', '#c9a96e',
      'iconColor', '#111111',
      'bubbleBg', '#1a1a1d',
      'bubbleTitleColor', '#f5f2eb',
      'bubbleTextColor', '#c8c4bc',
      'bubbleBorderColor', '#35353a',
      'borderWidth', 1,
      'borderRadius', 12,
      'shadowLevel', 'medium',
      'fontSize', 13,
      'maxWidth', 290,
      'padding', 14
    ),
    'supportPage', JSON_OBJECT(
      'title', 'پشتیبانی و ارتباط با دِناوند',
      'subtitle', 'تیم دِناوند آماده پاسخگویی به سوالات شما درباره محصولات، سفارش‌های سفارشی و پیگیری خرید است.',
      'intro', 'از طریق راه‌های ارتباطی زیر می‌توانید مستقیم با کارگاه و پشتیبانی دِناوند در تماس باشید.',
      'workingHours', '',
      'phone', JSON_OBJECT('enabled', true, 'label', 'تلفن پشتیبانی', 'value', '', 'description', ''),
      'telegram', JSON_OBJECT('enabled', true, 'label', 'تلگرام پشتیبانی', 'id', '', 'url', '', 'description', ''),
      'customMethods', JSON_ARRAY()
    )
  ),
  0,
  1
);
