# DENAVAND database migrations

Run migrations manually against a **backed-up** MySQL 8.0+ or MariaDB 10.6+ database, in numeric order:

1. `000_core_identity.sql` — users, sessions, OTP challenges, rate limits and auth audit log.
2. `001_payment_gateways.sql` — payment gateway configuration and transactions.
3. `002_support_assistant.sql` and `003_site_homepage_settings.sql` — support and public site settings (when needed by the deployed features).
4. `004_lasercalc_integration.sql` — desktop integration tables.
5. `005_customer_sms_login.sql` — add the `customer_login` purpose to existing OTP challenges.

Most table-creation migrations use additive `CREATE TABLE IF NOT EXISTS` statements. The customer SMS migration performs a non-destructive `ALTER TABLE` to add one enum value; it preserves existing OTP rows. Migrations do not create an initial owner account. The first owner must be provisioned through a controlled, one-time server-side setup procedure; never ship a default password or seed admin credential.

Do not run production migrations until a database backup has been verified. Confirm the SQL dialect/version and table constraints on a staging database first.
