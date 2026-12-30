-- ============================================================================
-- DENAVAND × LaserCalc Integration — Rollback Script (MANUAL USE ONLY!)
--
-- WARNING:
--   Running this script permanently deletes ALL LaserCalc integration tables
--   (devices, pairing codes, tokens, sync history, logs, conflicts, files meta,
--   workshop cost proposals, and inventory adjustment ledger).
--   It does NOT touch core DENAVAND tables (`products`, `orders`, `customers`,
--   `payments`, `payment_gateways`, `site_settings`, `homepage_settings`).
--
--   Take a full mysqldump backup BEFORE executing in production.
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS integration_audit_logs;
DROP TABLE IF EXISTS integration_files;
DROP TABLE IF EXISTS integration_workshop_financials;
DROP TABLE IF EXISTS integration_production_updates;
DROP TABLE IF EXISTS integration_product_cost_proposals;
DROP TABLE IF EXISTS integration_inventory_adjustments;
DROP TABLE IF EXISTS integration_conflicts;
DROP TABLE IF EXISTS integration_sync_logs;
DROP TABLE IF EXISTS integration_sync_jobs;
DROP TABLE IF EXISTS integration_sync_cursors;
DROP TABLE IF EXISTS integration_id_mappings;
DROP TABLE IF EXISTS integration_request_nonces;
DROP TABLE IF EXISTS integration_rate_limits;
DROP TABLE IF EXISTS integration_api_tokens;
DROP TABLE IF EXISTS integration_pairing_codes;
DROP TABLE IF EXISTS integration_devices;
DROP TABLE IF EXISTS integration_settings;

SET FOREIGN_KEY_CHECKS = 1;
