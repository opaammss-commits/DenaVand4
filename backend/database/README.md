# DENAVAND database migrations

Run the migrations against a **backed-up** MySQL 8.0+ or MariaDB 10.6+ database in this order:

1. `000_core_identity.sql` — users, sessions, OTP challenges, rate limits and authentication audit log.
2. `001_payment_gateways.sql` — payment gateway configuration and transaction ledger.
3. `002_support_assistant.sql` — support assistant draft/published settings and audit log.
4. `003_site_homepage_settings.sql` — site and homepage settings.
5. `004_lasercalc_integration.sql` — desktop integration devices, tokens, jobs, conflicts and files.
6. `005_catalog.sql` — categories and products; only the eight existing category definitions are seeded.
7. `006_orders_discounts.sql` — customers, orders, order items, status history, discount campaigns/coupons/redemptions and checkout configuration.
8. `007_customer_accounts.sql` — authenticated customer address book.
9. `008_payment_status_tokens.sql` — expiring hashed tokens for guest-safe payment result polling.
10. `009_custom_requests.sql` — persisted product customization and bulk-order requests, plus privacy-preserving rate-limit buckets.

All migrations are additive and use `CREATE TABLE IF NOT EXISTS` where applicable. No demo products, customer records, orders, discount coupons, prices, stock or admin credentials are seeded. The checkout configuration is intentionally unconfigured until an owner saves the real shipping and payment-instruction settings.

The first owner must be provisioned through the controlled server-side setup procedure documented in `backend/php/README.md`; never ship a default password or seed admin credential.

Do not run production migrations until a database backup has been verified. Apply and test the full migration chain on a staging database with the same MySQL/MariaDB major version first.
