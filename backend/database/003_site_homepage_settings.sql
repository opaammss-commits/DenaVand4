-- ============================================================================
-- DENAVAND — Homepage & Site Settings Schema (MySQL 8.0+ / MariaDB 10.6+)
-- Extends backend persistence without duplicating payment or support tables.
-- ============================================================================

CREATE TABLE IF NOT EXISTS site_settings (
  id TINYINT UNSIGNED NOT NULL,
  settings_json JSON NOT NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT chk_site_settings_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS homepage_settings (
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
  CONSTRAINT chk_homepage_settings_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Planned endpoints (to mount in existing PHP router with existing RBAC):
--   GET /api/settings/site          (public-safe branding, nav, footer)
--   PUT /api/admin/settings/site    (admin RBAC + CSRF)
--   GET /api/settings/homepage      (public-safe published_config only)
--   PUT /api/admin/settings/homepage (admin RBAC + CSRF; supports draft & publish)
