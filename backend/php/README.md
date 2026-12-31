# DENAVAND — PHP Payment Gateway Architecture

This directory contains the server-side PHP adapter architecture and MySQL/MariaDB schema designed to sit **outside the public web root**. It is **not** executed or bundled by Vite in the preview environment.

## 1. Database Migration
Run migrations in the exact numeric order documented in `backend/database/README.md`. The new `006_orders_discounts.sql` migration creates the orders table with payment-state columns; leave the legacy commented ALTER example in `001_payment_gateways.sql` untouched.

## 2. Environment Variable
Generate a 32-byte random key and place it **only** in your server environment (never in frontend code or `VITE_*`):

```bash
php -r "echo base64_encode(random_bytes(32)) . PHP_EOL;"
```

Set `security.payment_encryption_key` in the private `config.php` (a separate random key from `security.app_key`), or set `DENAVAND_PAYMENT_ENCRYPTION_KEY` in the server environment. A placeholder is included in `config.example.php` and `/.env.example`.

## 3. Central Router & RBAC
The central `backend/php/bootstrap.php` now wires `PaymentGatewayRegistry`, `CredentialVault`, `PaymentService`, and `PaymentController` when `DENAVAND_PAYMENT_ENCRYPTION_KEY` is configured. The payment initiation callback creates its pending order through `OrderRepository` (MySQL-authoritative price, discount, stock and shipping calculation); the callback settlement hook marks the order paid inside the same PDO transaction as payment verification. Gateway administration requires owner RBAC and same-origin checks.

### Endpoints
- `GET /api/admin/payment-gateways`
- `POST /api/admin/payment-gateways`
- `PUT /api/admin/payment-gateways/{id}`
- `DELETE /api/admin/payment-gateways/{id}`
- `POST /api/admin/payment-gateways/{id}/test`
- `GET /api/checkout/payment-methods`
- `POST /api/checkout/payment`
- `GET /api/payment/callback/{provider}`
- `GET /api/checkout/payment-status` — read-only lookup using a short-lived opaque bearer token; only a SHA-256 hash is stored in MySQL. The token is kept in `sessionStorage`, not LocalStorage.

## 4. Zibal Integration
`ZibalAdapter` now implements the JSON HTTPS request (`/v1/request`), payment redirect (`/start/{trackId}`) and server-to-server verification (`/v1/verify`). It sends and verifies amounts in Rials, checks the stored track ID, requires result `100`, and returns the gateway reference and verified amount for a second exact amount check in `PaymentService`. Browser callback flags are never treated as proof. The Zibal adapter deliberately reports connection testing as unsupported because a safe merchant-authentication probe would require creating a payment; the first successful real payment-initiation response marks the gateway connected. Do not claim live payment testing: no merchant credentials or real payment were supplied or used.


## 5. Core Backend Bootstrap

- Copy `config.example.php` to a private `config.php` outside the public web root.
- Configure HTTPS `app.base_url`, MySQL credentials, and a random base64-encoded 32-byte `security.app_key`.
- Point the API web root at `backend/php/public` (or route `/api/*` to its `index.php`).
- The backend uses the local Composer-free autoloader and PHP 8.2+ PDO MySQL; no Node.js, Composer or SSH is required on the production host.
- Apply migrations in the order listed in `backend/database/README.md` after taking a verified database backup.

## 6. Authentication and Administrative Authorization

The core auth API is mounted in `bootstrap.php`:

- `POST /api/auth/register`
- `POST /api/auth/login`
- `POST /api/auth/logout`
- `GET /api/auth/me`
- `POST /api/auth/password/reset`
- `POST /api/auth/phone/request-otp`
- `POST /api/auth/phone/verify-otp`

Customer accounts use mobile + password. Every admin role (`owner`, `customer_support`, `order_manager`) must complete SMS OTP after password verification. Admin sessions are tagged with `auth_level = sms_2fa`; `AuthMiddleware` refuses admin access without that assurance level.

SMS is fail-closed by default. The included `generic_json` transport requires a provider HTTPS endpoint and credentials in private server configuration. It is not considered production-ready until real delivery is configured and verified.

## 7. Catalog API

The catalog schema is `backend/database/005_catalog.sql`. It seeds the existing eight category definitions, but intentionally does not seed demo product prices or stock.

Public endpoints:
- `GET /api/catalog/products` — supports category, q, material(s), productType, collection, maxPrice, available, sort, limit, offset, featured and customizable filters.
- `GET /api/catalog/products/{id}`
- `GET /api/catalog/categories`

Protected admin endpoints:
- `GET /api/admin/catalog/products` — owner and order manager read access.
- `POST /api/admin/catalog/products`
- `PUT /api/admin/catalog/products/{id}`
- `DELETE /api/admin/catalog/products/{id}` — soft delete.
- `PATCH /api/admin/catalog/products/{id}/inventory` — order manager or owner.
- `PATCH /api/admin/catalog/products/{id}/production` — order manager or owner.
- `POST /api/admin/catalog/categories`
- `PUT /api/admin/catalog/categories/{id}`
- `DELETE /api/admin/catalog/categories/{id}`
- `POST /api/admin/catalog/media` — owner-only JPEG/PNG/WebP upload; returns a safe public URL.

Product/category mutations require the owner role, SMS-assured admin session and exact same-origin request. Prices are integer Toman values; nested galleries, variants, colors, size prices, collections and SEO are stored as JSON. Product image uploads are not yet part of this API; only safe HTTPS or root-relative media URLs are accepted.


For product image uploads, set `media.product_upload_dir` in private `config.php` to an absolute writable directory under the public web root (for example `/home/account/public_html/uploads/products`) and keep `media.product_public_path` aligned (default `/uploads/products`). The upload service uses random filenames, validates actual image bytes and dimensions, limits uploads to 5 MB, rejects SVG, and creates Apache rules to disable directory listing and script execution in the upload folder.

## 8. Orders, Customers, Discounts and Checkout

The additive `backend/database/006_orders_discounts.sql` migration creates customer records, immutable order/item snapshots, order status history, discount campaigns/coupons/redemptions, and checkout settings. It does not seed fake orders, customers, coupon codes, shipping prices or bank details.

Checkout configuration must be completed by an owner before orders can be created:
- `GET /api/checkout/settings` returns public-safe shipping/manual-transfer settings.
- `GET /api/admin/settings/checkout`
- `PUT /api/admin/settings/checkout` — owner-only shipping cost, free-shipping threshold, courier extra and optional manual-transfer instructions.
- `POST /api/checkout/orders` — guest or authenticated customer checkout. The server loads product prices/variants from MySQL, evaluates coupons and campaigns under row locks, calculates shipping, and persists the order atomically. Client prices and totals are ignored. An idempotency key is required.
- `GET /api/account/orders` — authenticated customer's own orders.
- `GET /api/admin/orders` and `GET /api/admin/orders/{id}` — role-protected order views.
- `PATCH /api/admin/orders/{id}/status` — owner/order-manager only; enforces allowed status transitions and prevents production status before payment is confirmed.
- `PATCH /api/admin/orders/{id}/manual-payment` — owner-only review of a configured card-transfer payment; stores the reference and records the exact Toman-to-Rial amount in the order audit history.
- `GET /api/admin/customers` — customer-support/owner view.
- `GET|POST /api/admin/discount-campaigns`, `PUT|DELETE /api/admin/discount-campaigns/{id}`, and `GET|PUT /api/admin/discount-settings` — owner-only discount configuration.

Coupon usage caps, per-customer limits, first-purchase rules, date windows, product/category eligibility and stacking settings are evaluated on the server. Redemption counts are updated in the same order transaction. A coupon that fails server validation blocks checkout.

Customer account endpoints are mounted after migration `007_customer_accounts.sql`:
- `GET /api/account/profile` and `PUT /api/account/profile` — authenticated customer profile.
- `GET /api/account/addresses`, `POST /api/account/addresses`, `PUT /api/account/addresses/{id}`, `DELETE /api/account/addresses/{id}` — owner-scoped address book with one default address per account.

**Current integration boundary:** storefront checkout now submits orders through the PHP/MySQL API; admin orders, customers, checkout settings and advanced discount campaign/settings screens use the protected server endpoints. The customer account page uses server authentication, persistent profile/address data and authenticated order history. Online gateway initiation, callback settlement and token-protected status polling are wired. The Zibal adapter is implemented, but live merchant credentials and an end-to-end payment have not been tested. No order is considered paid until the payment service verifies it server-to-server or an owner completes the configured manual-transfer review. Real payment testing remains prohibited without explicit approval.

Payment result polling requires migration `008_payment_status_tokens.sql`. The payment credential vault requires a separate base64-encoded 32-byte `security.payment_encryption_key` in private `config.php` (or `DENAVAND_PAYMENT_ENCRYPTION_KEY` in the server environment). The checkout settings row is intentionally unconfigured after migration. The owner must enter actual shipping charges and any manual-transfer details; no demo defaults are treated as production values.


## 9. LaserCalc Integration

The central router now wires the existing LaserCalc device API and admin controller after migration `004_lasercalc_integration.sql`.

Required private configuration:
- `security.lasercalc_token_pepper`: base64-encoded random value of at least 32 bytes, separate from the application and payment keys.
- `storage.lasercalc_dir`: writable absolute directory outside `public_html`; uploaded DXF/PDF/image files are never stored in a public path.

The admin routes live under `/api/v1/admin/integrations/lasercalc/*`; desktop routes live under `/api/v1/lasercalc/*`. Admin reads require an SMS-verified admin session and `lasercalc.view`; mutations require owner-level permission and same-origin checks. Desktop requests use paired device bearer tokens, rotating refresh tokens, timestamp/nonce replay protection and device revocation.

The MySQL providers use keyset cursors. Product feeds deliberately omit DENAVAND sale prices. Order feeds include only paid production-eligible orders and omit sale amounts and street addresses. Customer feeds are minimized to name, city, province and shipping phone; credentials, OTPs, sessions and email are never exposed.

Production status updates can only advance paid orders through the configured production transitions; LaserCalc cannot set payment/refund fields. Inventory adjustments are staged for owner review; approved product adjustments update stock transactionally. Material adjustments remain review-only until a first-class material inventory table exists. Cost proposals can be reviewed or archived but never change the DENAVAND selling price. Financial summaries take confirmed revenue from paid DENAVAND orders and workshop expenses from the LaserCalc ledger.

The website admin panel now exposes device/sync/log/settings screens plus inventory-adjustment and cost-proposal review screens. Live device pairing, file transfer and two-way sync still require deployment configuration and an actual LaserCalc desktop device; they have not been claimed as live-tested.
