-- Rollback for 005_catalog.sql
-- Run only after exporting any catalog data that must be retained.
-- Products are dropped before categories because of the foreign-key dependency.
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS categories;
