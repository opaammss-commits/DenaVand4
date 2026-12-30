-- ============================================================================
-- DENAVAND × LaserCalc Integration Schema
-- Migration: 004_lasercalc_integration.sql
-- Compatible with MySQL 8.0+ / MariaDB 10.6+ (InnoDB, utf8mb4)
--
-- DESIGN PRINCIPLES:
--  1. Zero destructive operations — does NOT drop or alter existing DENAVAND
--     products, orders, customers, payments, or settings tables.
--  2. Independent database boundary: LaserCalc Desktop (Tauri + SQLite) NEVER
--     connects directly to this MySQL database; it speaks only via /api/v1/.
--  3. Secrets & credentials: pairing codes, access tokens, and refresh tokens
--     are stored EXCLUSIVELY as cryptographic SHA-256/HMAC hashes.
--  4. Authoritative boundaries:
--       - Selling price, payment status, refunds, publication, customer auth -> DENAVAND
--       - Production progress, material consumption, workshop costs/expenses -> LaserCalc
--  5. Idempotency: UNIQUE constraints guard repeated sync retries against
--     duplicate inventory adjustments, financial records, and job entries.
-- ============================================================================

-- 1. Singleton server-side integration settings
CREATE TABLE IF NOT EXISTS integration_settings (
  id TINYINT UNSIGNED NOT NULL,
  integration_key VARCHAR(40) NOT NULL DEFAULT 'lasercalc',
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  api_version VARCHAR(16) NOT NULL DEFAULT 'v1',
  registration_policy ENUM('pairing_code_only', 'disabled') NOT NULL DEFAULT 'pairing_code_only',
  pairing_code_ttl_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  access_token_ttl_minutes INT UNSIGNED NOT NULL DEFAULT 60,
  refresh_token_ttl_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  max_file_size_mb SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  allowed_file_types JSON NOT NULL,
  log_retention_days SMALLINT UNSIGNED NOT NULL DEFAULT 90,
  sync_auto_enabled TINYINT(1) NOT NULL DEFAULT 0,
  sync_paused TINYINT(1) NOT NULL DEFAULT 0,
  sync_interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  sync_products_enabled TINYINT(1) NOT NULL DEFAULT 1,
  sync_orders_enabled TINYINT(1) NOT NULL DEFAULT 1,
  sync_customers_enabled TINYINT(1) NOT NULL DEFAULT 0,
  sync_inventory_enabled TINYINT(1) NOT NULL DEFAULT 1,
  sync_production_status_enabled TINYINT(1) NOT NULL DEFAULT 1,
  sync_financial_enabled TINYINT(1) NOT NULL DEFAULT 0,
  sync_files_enabled TINYINT(1) NOT NULL DEFAULT 1,
  conflict_policy_default ENUM('denavand_wins', 'lasercalc_wins', 'manual_review') NOT NULL DEFAULT 'manual_review',
  conflict_policies_json JSON NOT NULL,
  status_mapping_json JSON NOT NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_integration_settings_key (integration_key),
  CONSTRAINT chk_integration_settings_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed default DISABLED configuration (never pretends to be connected).
INSERT IGNORE INTO integration_settings (
  id,
  integration_key,
  is_enabled,
  allowed_file_types,
  conflict_policies_json,
  status_mapping_json
) VALUES (
  1,
  'lasercalc',
  0,
  JSON_ARRAY('jpg', 'jpeg', 'png', 'webp', 'pdf', 'dxf'),
  JSON_OBJECT(
    'product_selling_price', 'denavand_wins',
    'product_publication', 'denavand_wins',
    'payment_status', 'denavand_wins',
    'refund_status', 'denavand_wins',
    'customer_credentials', 'denavand_wins',
    'production_progress', 'lasercalc_wins',
    'workshop_expenses', 'lasercalc_wins',
    'production_cost', 'lasercalc_wins',
    'product_specs', 'manual_review',
    'inventory_quantity', 'manual_review'
  ),
  JSON_OBJECT(
    'queued', 'pending',
    'design_review', 'processing',
    'cutting', 'processing',
    'engraving', 'processing',
    'assembly', 'processing',
    'quality_check', 'processing',
    'ready_to_ship', 'ready_to_ship',
    'completed', 'ready_to_ship',
    'on_hold', 'on_hold'
  )
);

-- 2. Registered LaserCalc desktop installations
CREATE TABLE IF NOT EXISTS integration_devices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_uid VARCHAR(64) NOT NULL,
  integration_key VARCHAR(40) NOT NULL DEFAULT 'lasercalc',
  device_name VARCHAR(120) NOT NULL,
  hostname VARCHAR(120) NULL,
  os_info VARCHAR(120) NULL,
  app_version VARCHAR(40) NULL,
  status ENUM('active', 'disabled', 'revoked') NOT NULL DEFAULT 'active',
  health_status ENUM('never_connected', 'healthy', 'warning', 'error') NOT NULL DEFAULT 'never_connected',
  last_ip VARCHAR(45) NULL,
  last_seen_at DATETIME NULL,
  last_sync_success_at DATETIME NULL,
  last_sync_error_at DATETIME NULL,
  last_error_message VARCHAR(300) NULL,
  permissions_json JSON NULL,
  paired_by_user_id BIGINT UNSIGNED NULL,
  paired_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_by_user_id BIGINT UNSIGNED NULL,
  revoked_at DATETIME NULL,
  revoke_reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_integration_devices_uid (device_uid),
  KEY idx_integration_devices_status (integration_key, status, last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Short-lived, single-use pairing codes (hashed only!)
CREATE TABLE IF NOT EXISTS integration_pairing_codes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  integration_key VARCHAR(40) NOT NULL DEFAULT 'lasercalc',
  code_hash CHAR(64) NOT NULL,
  code_hint VARCHAR(12) NOT NULL,
  intended_device_name VARCHAR(120) NOT NULL,
  created_by_user_id BIGINT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  used_by_device_id BIGINT UNSIGNED NULL,
  revoked_at DATETIME NULL,
  attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pairing_code_hash (code_hash),
  KEY idx_pairing_active (integration_key, expires_at, used_at, revoked_at),
  CONSTRAINT fk_pairing_device
    FOREIGN KEY (used_by_device_id) REFERENCES integration_devices(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Device API tokens (access + single-use rotating refresh tokens, hashed only!)
CREATE TABLE IF NOT EXISTS integration_api_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id BIGINT UNSIGNED NOT NULL,
  token_family VARCHAR(64) NOT NULL,
  token_type ENUM('access', 'refresh') NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  rotated_at DATETIME NULL,
  revoked_at DATETIME NULL,
  revoke_reason VARCHAR(160) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_integration_token_hash (token_hash),
  KEY idx_integration_tokens_device (device_id, token_type, revoked_at, expires_at),
  KEY idx_integration_tokens_family (token_family),
  CONSTRAINT fk_api_tokens_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Rate-limit buckets (shared-hosting DB backed, no Redis required)
CREATE TABLE IF NOT EXISTS integration_rate_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  bucket_key CHAR(64) NOT NULL,
  window_start DATETIME NOT NULL,
  hit_count INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rate_limit_bucket (bucket_key),
  KEY idx_rate_limit_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Replay-protection nonce cache (per device + nonce, short TTL)
CREATE TABLE IF NOT EXISTS integration_request_nonces (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id BIGINT UNSIGNED NOT NULL,
  nonce_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_device_nonce (device_id, nonce_hash),
  KEY idx_nonce_expires (expires_at),
  CONSTRAINT fk_nonces_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Stable cross-system ID mapping (DENAVAND <-> LaserCalc)
CREATE TABLE IF NOT EXISTS integration_id_mappings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  integration_key VARCHAR(40) NOT NULL DEFAULT 'lasercalc',
  entity_type ENUM('product', 'order', 'customer', 'material', 'category', 'file') NOT NULL,
  denavand_id VARCHAR(64) NOT NULL,
  external_id VARCHAR(128) NOT NULL,
  device_id BIGINT UNSIGNED NULL,
  last_synced_hash CHAR(64) NULL,
  last_synced_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_map_denavand (integration_key, entity_type, denavand_id),
  UNIQUE KEY uq_map_external (integration_key, entity_type, external_id),
  KEY idx_map_device (device_id),
  CONSTRAINT fk_map_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Incremental synchronization cursors per device & resource
CREATE TABLE IF NOT EXISTS integration_sync_cursors (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id BIGINT UNSIGNED NOT NULL,
  resource_type ENUM('products', 'orders', 'customers', 'inventory', 'production_status', 'financial', 'files') NOT NULL,
  cursor_value VARCHAR(255) NULL,
  last_server_timestamp DATETIME NULL,
  records_synced_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cursor_device_resource (device_id, resource_type),
  CONSTRAINT fk_cursor_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Synchronization job queue & retry history
CREATE TABLE IF NOT EXISTS integration_sync_jobs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_uid VARCHAR(64) NOT NULL,
  integration_key VARCHAR(40) NOT NULL DEFAULT 'lasercalc',
  device_id BIGINT UNSIGNED NULL,
  direction ENUM('pull', 'push', 'bidirectional') NOT NULL,
  resource_type ENUM('products', 'orders', 'customers', 'inventory', 'production_status', 'financial', 'files', 'full') NOT NULL,
  idempotency_key VARCHAR(128) NULL,
  status ENUM('pending', 'running', 'completed', 'partial', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
  attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
  records_processed INT UNSIGNED NOT NULL DEFAULT 0,
  records_failed INT UNSIGNED NOT NULL DEFAULT 0,
  conflict_count INT UNSIGNED NOT NULL DEFAULT 0,
  triggered_by ENUM('manual_admin', 'scheduled', 'device_request', 'retry') NOT NULL DEFAULT 'manual_admin',
  triggered_by_user_id BIGINT UNSIGNED NULL,
  summary_json JSON NULL,
  error_message VARCHAR(400) NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  next_retry_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sync_job_uid (job_uid),
  UNIQUE KEY uq_sync_job_idempotency (idempotency_key),
  KEY idx_sync_jobs_status (integration_key, status, created_at),
  KEY idx_sync_jobs_device (device_id, created_at),
  CONSTRAINT fk_sync_jobs_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Detailed sync logs (sanitized metadata only — NO secrets/PII)
CREATE TABLE IF NOT EXISTS integration_sync_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id BIGINT UNSIGNED NULL,
  device_id BIGINT UNSIGNED NULL,
  resource_type VARCHAR(40) NOT NULL,
  entity_id VARCHAR(64) NULL,
  direction ENUM('pull', 'push', 'system') NOT NULL DEFAULT 'system',
  result ENUM('success', 'warning', 'conflict', 'skipped', 'error') NOT NULL,
  message VARCHAR(400) NOT NULL,
  meta_json JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sync_logs_job (job_id),
  KEY idx_sync_logs_device (device_id, created_at),
  KEY idx_sync_logs_result (result, created_at),
  CONSTRAINT fk_sync_logs_job
    FOREIGN KEY (job_id) REFERENCES integration_sync_jobs(id)
    ON DELETE SET NULL,
  CONSTRAINT fk_sync_logs_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Conflict review queue (never silently overwrite authoritative fields)
CREATE TABLE IF NOT EXISTS integration_conflicts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  conflict_uid VARCHAR(64) NOT NULL,
  integration_key VARCHAR(40) NOT NULL DEFAULT 'lasercalc',
  device_id BIGINT UNSIGNED NULL,
  entity_type ENUM('product', 'order', 'customer', 'inventory', 'material', 'financial') NOT NULL,
  entity_id VARCHAR(64) NOT NULL,
  field_name VARCHAR(80) NOT NULL,
  policy_applied ENUM('denavand_wins', 'lasercalc_wins', 'manual_review') NOT NULL,
  denavand_value_json JSON NULL,
  lasercalc_value_json JSON NULL,
  resolution_status ENUM('open', 'resolved_denavand', 'resolved_lasercalc', 'resolved_custom', 'dismissed') NOT NULL DEFAULT 'open',
  resolved_value_json JSON NULL,
  resolved_by_user_id BIGINT UNSIGNED NULL,
  resolved_at DATETIME NULL,
  resolution_note VARCHAR(300) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_conflict_uid (conflict_uid),
  KEY idx_conflicts_status (integration_key, resolution_status, created_at),
  KEY idx_conflicts_entity (entity_type, entity_id),
  CONSTRAINT fk_conflicts_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Explicit idempotent inventory adjustments & material consumption ledger
CREATE TABLE IF NOT EXISTS integration_inventory_adjustments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  operation_id VARCHAR(128) NOT NULL,
  device_id BIGINT UNSIGNED NOT NULL,
  entity_kind ENUM('product', 'material') NOT NULL,
  entity_ref VARCHAR(64) NOT NULL,
  quantity_delta DECIMAL(12, 3) NOT NULL,
  unit VARCHAR(24) NOT NULL DEFAULT 'unit',
  reason VARCHAR(255) NOT NULL,
  applied_status ENUM('pending_review', 'applied', 'rejected') NOT NULL DEFAULT 'pending_review',
  previous_qty DECIMAL(12, 3) NULL,
  resulting_qty DECIMAL(12, 3) NULL,
  source_timestamp DATETIME NULL,
  server_received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  applied_by_user_id BIGINT UNSIGNED NULL,
  applied_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inv_adj_operation (operation_id),
  KEY idx_inv_adj_entity (entity_kind, entity_ref, server_received_at),
  KEY idx_inv_adj_device (device_id, server_received_at),
  CONSTRAINT fk_inv_adj_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. Workshop cost & pricing suggestions (kept SEPARATE from selling price!)
-- DENAVAND manual selling price (`products.price`) is NEVER modified by LaserCalc.
CREATE TABLE IF NOT EXISTS integration_product_cost_proposals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  operation_id VARCHAR(128) NOT NULL,
  device_id BIGINT UNSIGNED NOT NULL,
  product_id VARCHAR(64) NOT NULL,
  production_cost_toman BIGINT UNSIGNED NULL,
  material_cost_toman BIGINT UNSIGNED NULL,
  labor_cost_toman BIGINT UNSIGNED NULL,
  suggested_price_toman BIGINT UNSIGNED NULL,
  specs_json JSON NULL,
  notes VARCHAR(500) NULL,
  review_status ENUM('pending', 'reviewed', 'archived') NOT NULL DEFAULT 'pending',
  reviewed_by_user_id BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cost_proposal_op (operation_id),
  KEY idx_cost_proposal_product (product_id, created_at),
  CONSTRAINT fk_cost_proposal_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. Workshop production status updates & order sync trail
CREATE TABLE IF NOT EXISTS integration_production_updates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  operation_id VARCHAR(128) NOT NULL,
  device_id BIGINT UNSIGNED NOT NULL,
  order_id VARCHAR(64) NOT NULL,
  lasercalc_status VARCHAR(64) NOT NULL,
  mapped_order_status VARCHAR(64) NULL,
  progress_percent TINYINT UNSIGNED NULL,
  workshop_note VARCHAR(500) NULL,
  applied_to_order TINYINT(1) NOT NULL DEFAULT 0,
  source_timestamp DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_prod_update_op (operation_id),
  KEY idx_prod_update_order (order_id, created_at),
  CONSTRAINT fk_prod_update_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. Workshop financial cost entries (strictly separate from customer payments!)
CREATE TABLE IF NOT EXISTS integration_workshop_financials (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  operation_id VARCHAR(128) NOT NULL,
  device_id BIGINT UNSIGNED NOT NULL,
  entry_type ENUM('production_cost', 'material_cost', 'workshop_expense') NOT NULL,
  order_id VARCHAR(64) NULL,
  product_id VARCHAR(64) NULL,
  amount_toman BIGINT UNSIGNED NOT NULL,
  description VARCHAR(300) NOT NULL,
  entry_date DATE NOT NULL,
  meta_json JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_workshop_fin_op (operation_id),
  KEY idx_workshop_fin_order (order_id),
  KEY idx_workshop_fin_date (entry_date, entry_type),
  CONSTRAINT fk_workshop_fin_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. Authenticated file vault metadata (files stored strictly outside web root)
CREATE TABLE IF NOT EXISTS integration_files (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  file_uid VARCHAR(64) NOT NULL,
  device_id BIGINT UNSIGNED NULL,
  uploaded_by_user_id BIGINT UNSIGNED NULL,
  entity_type ENUM('product', 'order', 'workshop') NOT NULL,
  entity_id VARCHAR(64) NULL,
  original_name VARCHAR(200) NOT NULL,
  stored_name VARCHAR(120) NOT NULL,
  extension VARCHAR(12) NOT NULL,
  mime_type VARCHAR(120) NOT NULL,
  size_bytes BIGINT UNSIGNED NOT NULL,
  sha256_hash CHAR(64) NOT NULL,
  is_private TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_integration_file_uid (file_uid),
  UNIQUE KEY uq_integration_file_stored (stored_name),
  KEY idx_integration_files_entity (entity_type, entity_id),
  CONSTRAINT fk_files_device
    FOREIGN KEY (device_id) REFERENCES integration_devices(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. Comprehensive security & admin audit trail (NO secrets, OTPs, or tokens!)
CREATE TABLE IF NOT EXISTS integration_audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  integration_key VARCHAR(40) NOT NULL DEFAULT 'lasercalc',
  event_type VARCHAR(64) NOT NULL,
  severity ENUM('info', 'warning', 'error', 'security') NOT NULL DEFAULT 'info',
  result ENUM('success', 'failure', 'blocked', 'warning') NOT NULL DEFAULT 'success',
  actor_type ENUM('admin', 'device', 'system', 'anonymous') NOT NULL DEFAULT 'system',
  actor_user_id BIGINT UNSIGNED NULL,
  device_id BIGINT UNSIGNED NULL,
  related_entity_type VARCHAR(40) NULL,
  related_entity_id VARCHAR(64) NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(200) NULL,
  safe_message VARCHAR(400) NOT NULL,
  details_json JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_event (integration_key, event_type, created_at),
  KEY idx_audit_device (device_id, created_at),
  KEY idx_audit_result (result, severity, created_at),
  KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Reference RBAC permissions to register in your existing permissions/roles table:
--   - lasercalc.view             (owner, order_manager, customer_support [read-only limited])
--   - lasercalc.manage           (owner)  -> enable/disable integration, edit settings
--   - lasercalc.devices.manage   (owner)  -> generate pairing code, disable/revoke devices
--   - lasercalc.sync.manage      (owner, order_manager) -> trigger/pause/resume/retry sync
--   - lasercalc.conflicts.resolve(owner, order_manager) -> resolve conflicts
--   - lasercalc.financial.view   (owner)  -> view financial summaries
--   - lasercalc.files.manage     (owner, order_manager) -> upload/download workshop files
--   NOTE: Mandatory SMS 2FA remains enforced by existing admin auth middleware.
-- ----------------------------------------------------------------------------
