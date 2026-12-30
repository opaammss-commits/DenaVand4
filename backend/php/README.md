# DENAVAND PHP Backend — Core & Authentication

PHP 8.2+, MySQL/MariaDB, shared-hosting compatible. No Composer, Node.js, Docker or SSH is required on the production host.

## Deployment layout

Keep the repository's public files in the web document root. The `backend/` directory may remain beside `api/` because PHP includes it; direct HTTP access to backend files is denied by `backend/php/.htaccess` and `backend/database/.htaccess`. Do not move `backend/` without updating the include path in `api/index.php`.

The root `.htaccess` routes `/api/*` requests to `api/index.php`. Apache `mod_rewrite` and PHP 8.2+ are required. HTTPS is mandatory outside explicit local development.

## Database migrations

Back up the database first, then apply the SQL files in numeric order:

1. `backend/database/001_payment_gateways.sql`
2. `backend/database/002_support_assistant.sql`
3. `backend/database/003_site_homepage_settings.sql`
4. `backend/database/004_lasercalc_integration.sql`
5. `backend/database/005_core_auth.sql`

The core migration creates `users`, `auth_otps`, `auth_sessions`, and `auth_rate_limits`. Existing demo/localStorage data is not migrated automatically by this stage.

## Server configuration

Set these values in the hosting control panel or server environment. Never put real secrets in Git, JavaScript, `VITE_*`, or a publicly served file.

- `DENAVAND_DB_HOST`
- `DENAVAND_DB_NAME`
- `DENAVAND_DB_USER`
- `DENAVAND_DB_PASSWORD`
- `DENAVAND_SMS_ENDPOINT` — HTTPS endpoint of the selected SMS provider.
- `DENAVAND_SMS_METHOD` — normally `POST`.
- `DENAVAND_SMS_AUTH_HEADER` and `DENAVAND_SMS_AUTH_VALUE` — provider authentication header/value.
- `DENAVAND_SMS_JSON_TEMPLATE` — provider-specific JSON body; supports `{{to}}` and `{{message}}` placeholders.
- `DENAVAND_ALLOW_INSECURE_LOCAL` — set to `1` only for local development; never on production.

Example template (provider API formats differ; adapt to the selected provider):

```json
{"to":{{to}},"message":{{message}}}
```

The SMS adapter intentionally does not assume a vendor's API contract. Until a real provider endpoint and credentials are configured and a real delivery test is completed, SMS verification is **not production-ready**. No fake OTP or success path is provided.

## First owner account

After applying migrations and setting database environment variables, run from the server CLI:

```bash
php backend/php/bin/create-owner.php
```

This is CLI-only, refuses to create another owner when one already exists, and does not expose an admin-registration endpoint. Choose a strong password. Every owner, customer-support, and order-manager login requires SMS OTP verification.

## Implemented authentication endpoints

- `POST /api/auth/phone/request-otp` — register/reset OTP delivery.
- `POST /api/auth/phone/verify-otp` — validates a code without consuming it; final registration/reset consumes it.
- `POST /api/auth/register` — mobile + password + verified OTP.
- `POST /api/auth/login` — customer session, or starts mandatory SMS 2FA for admin roles.
- `POST /api/auth/admin/verify-otp` — completes admin 2FA.
- `POST /api/auth/password/reset` — resets a customer password using SMS OTP.
- `GET /api/auth/me` — returns the current server session.
- `POST /api/auth/logout` — revokes the current session.

Sessions use opaque random tokens stored only as SHA-256 hashes in MySQL and an HttpOnly, SameSite=Lax cookie. A separate CSRF cookie is used for authenticated mutations. Passwords and OTPs are stored as one-way password hashes. OTPs expire after five minutes, allow at most five verification attempts, and requests are throttled. Login attempts are throttled per mobile/IP bucket.

## Current limitations

- SMS transport is provider-configurable but must be adapted to the selected provider's actual payload and tested on the target host.
- Admin page loading is gated by a verified server-side admin session and SMS 2FA. Existing admin business operations still use the current frontend demo/localStorage layer until their respective database-backed APIs are implemented.
- Product, category, order, checkout, and customer CRUD APIs are not yet part of this stage.
- Existing payment and LaserCalc controllers are not yet wired into the central router.
- Do not describe the complete shop as production-ready until remaining data APIs, payment provider integration, security review, and deployment tests are completed.


## CI validation

GitHub Actions runs PHP 8.2 syntax checks and the Vite production build for feature branches and pull requests. Passing CI confirms syntax/build only; it does not replace database, SMS delivery, payment, or target-host integration tests.

The frontend CI install uses npm's legacy peer resolution only to accommodate the repository's pre-existing optional Vite/esbuild peer range mismatch; this does not change or suppress runtime build errors.

CI also applies the core authentication migration to a temporary MariaDB 10.11 service and checks that all four identity/session tables are created.

### Server-side role policy

- `owner`: full permission set.
- `customer_support`: customer read/support and order read; cannot change order status.
- `order_manager`: order read/status updates, product read, inventory and production management, and LaserCalc read access.

Admin SMS verification is bound to the password factor: the password is re-verified when the one-time code is submitted. The dashboard is loaded only after the server's RBAC-guarded admin session endpoint confirms an allowed role.
