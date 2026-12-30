-- ============================================================================
-- DENAVAND — Payment Gateway Management & Transaction Verification Schema
-- Compatible with MySQL 8.0+ / MariaDB 10.6+ (InnoDB, utf8mb4)
--
-- SECURITY NOTES:
--  1. `credentials_encrypted` holds AES-256-GCM ciphertext encrypted with the
--     server-side `DENAVAND_PAYMENT_ENCRYPTION_KEY` env secret. Plaintext keys,
--     PINs, passwords, and merchant secrets MUST NEVER be stored in this DB.
--  2. `credentials_meta` stores non-sensitive display hints only (e.g. hasValue,
--     masked last-4 suffix) so the admin UI never receives plaintext secrets.
--  3. `payment_transactions` enforces UNIQUE constraints to block duplicate
--     callbacks and replay processing.
-- ============================================================================

CREATE TABLE IF NOT EXISTS payment_gateways (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider_key VARCHAR(64) NOT NULL,
  display_name VARCHAR(120) NOT NULL,
  description VARCHAR(500) NULL,
  environment ENUM('sandbox', 'production') NOT NULL DEFAULT 'sandbox',
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  -- Optional DB-enforced guard helper: 1 when is_default=1, NULL otherwise.
  -- Allows at most ONE default gateway atomically at the database level.
  default_guard TINYINT(1) GENERATED ALWAYS AS (CASE WHEN is_default = 1 THEN 1 ELSE NULL END) STORED,
  credentials_encrypted LONGTEXT NULL,
  credentials_meta JSON NULL,
  public_settings JSON NULL,
  connection_status ENUM('unconfigured', 'disconnected', 'connected', 'error') NOT NULL DEFAULT 'unconfigured',
  last_checked_at DATETIME NULL,
  last_error_message VARCHAR(500) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_gateways_single_default (default_guard),
  KEY idx_payment_gateways_provider (provider_key),
  KEY idx_payment_gateways_enabled (is_enabled, is_default, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reference order payment columns (adapt to existing `orders` table in PHP backend).
-- If `orders` already exists, apply only the missing columns via ALTER TABLE.
/*
ALTER TABLE orders
  ADD COLUMN payment_status ENUM('unpaid', 'pending', 'paid', 'failed', 'cancelled', 'refunded') NOT NULL DEFAULT 'unpaid',
  ADD COLUMN payment_gateway_id BIGINT UNSIGNED NULL,
  ADD COLUMN payment_reference_id VARCHAR(191) NULL,
  ADD COLUMN paid_amount_irr BIGINT UNSIGNED NULL,
  ADD COLUMN paid_at DATETIME NULL,
  ADD KEY idx_orders_payment_status (payment_status),
  ADD CONSTRAINT fk_orders_payment_gateway
    FOREIGN KEY (payment_gateway_id) REFERENCES payment_gateways(id)
    ON DELETE SET NULL;
*/

CREATE TABLE IF NOT EXISTS payment_transactions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id VARCHAR(64) NOT NULL,
  gateway_id BIGINT UNSIGNED NOT NULL,
  provider_key VARCHAR(64) NOT NULL,
  idempotency_key VARCHAR(128) NOT NULL,
  authority VARCHAR(191) NULL,
  reference_id VARCHAR(191) NULL,
  amount_toman BIGINT UNSIGNED NOT NULL,
  amount_irr BIGINT UNSIGNED NOT NULL,
  currency ENUM('IRR', 'IRT') NOT NULL DEFAULT 'IRR',
  status ENUM(
    'initiated',
    'redirected',
    'verifying',
    'paid',
    'failed',
    'cancelled',
    'amount_mismatch',
    'duplicate_callback'
  ) NOT NULL DEFAULT 'initiated',
  gateway_status_code VARCHAR(64) NULL,
  card_pan_masked VARCHAR(32) NULL,
  callback_count INT UNSIGNED NOT NULL DEFAULT 0,
  -- Sanitized JSON only (NEVER store raw secret headers, tokens, or API keys)
  request_meta JSON NULL,
  verify_meta JSON NULL,
  verified_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_tx_idempotency (idempotency_key),
  UNIQUE KEY uq_payment_tx_provider_authority (provider_key, authority),
  UNIQUE KEY uq_payment_tx_provider_reference (provider_key, reference_id),
  KEY idx_payment_tx_order (order_id),
  KEY idx_payment_tx_status (status),
  CONSTRAINT fk_payment_tx_gateway
    FOREIGN KEY (gateway_id) REFERENCES payment_gateways(id)
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  gateway_id BIGINT UNSIGNED NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  action VARCHAR(64) NOT NULL,
  details JSON NULL,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_payment_audit_gateway (gateway_id),
  KEY idx_payment_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
