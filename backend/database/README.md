# DENAVAND database migrations

Run migrations manually against a **backed-up** MySQL 8.0+ or MariaDB 10.6+ database, in numeric order:

1. `000_core_identity.sql` — users, sessions, OTP challenges, rate limits and auth audit log.
2. `001_payment_gateways.sql` — payment gateway configuration and transactions.
3. `004_lasercalc_integration.sql` — desktop integration tables.

All migrations use additive `CREATE TABLE IF NOT EXISTS` statements. Catalog migration seeds the eight existing category definitions but deliberately does not seed demo products, prices or stock. It does not create an initial owner account. The first owner must be provisioned through a controlled, one-time server-side setup procedure; never ship a default password or seed admin credential.

Do not run production migrations until a database backup has been verified. Confirm the SQL dialect/version and table constraints on a staging database first.
