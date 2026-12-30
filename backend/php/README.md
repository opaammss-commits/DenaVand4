# DENAVAND — PHP Payment Gateway Architecture

This directory contains the server-side PHP adapter architecture and MySQL/MariaDB schema designed to sit **outside the public web root**. It is **not** executed or bundled by Vite in the preview environment.

## 1. Database Migration
Run `/backend/database/001_payment_gateways.sql` against your MySQL 8.0+ or MariaDB 10.6+ database.
Uncomment and adapt the `ALTER TABLE orders` block to match your existing `orders` table schema.

## 2. Environment Variable
Generate a 32-byte random key and place it **only** in your server environment (never in frontend code or `VITE_*`):

```bash
php -r "echo base64_encode(random_bytes(32)) . PHP_EOL;"
```

Set it as `DENAVAND_PAYMENT_ENCRYPTION_KEY` (placeholder added to `/.env.example`).

## 3. Wire Existing Router & RBAC
Instantiate `PaymentGatewayRegistry`, `CredentialVault`, `PaymentService`, and `PaymentController` inside your existing PHP bootstrap, passing:
- Existing `PDO` connection
- Existing admin RBAC guard callable (`payment_gateways.manage` permission)
- Existing CSRF / Same-Origin verification callable
- Server-side `$createPendingOrder` callable (MUST recompute prices/discounts/shipping strictly from MySQL)
- Server-side `$markOrderPaid` callable (runs atomically inside `verifyCallback()` transaction)

### Endpoints
- `GET /api/admin/payment-gateways`
- `POST /api/admin/payment-gateways`
- `PUT /api/admin/payment-gateways/{id}`
- `DELETE /api/admin/payment-gateways/{id}`
- `POST /api/admin/payment-gateways/{id}/test`
- `GET /api/checkout/payment-methods`
- `POST /api/checkout/payment`
- `GET /api/payment/callback/{provider}`
- `GET /api/checkout/payment-status` (implement read-only lookup returning `verifiedByServer`, `status`, `orderId`, `referenceId`, `amountToman`, `paidAt` scoped to the authenticated customer or signed checkout token)

## 4. Adding a Real Iranian PSP Integration
1. Open the target adapter in `/backend/php/Payment/Adapters/` (or create a new class implementing `PaymentGatewayInterface`).
2. Implement `initiatePayment()`, `verifyCallback()`, and (if supported) `testConnection()` using the provider's official HTTPS API via cURL/Guzzle.
3. Verify the returned `amount` matches `$transaction['amount_irr']` and return the official `referenceId`.
4. Set `supportsConnectionTest => true` in `getMetadata()` once real testing works.
5. Register any brand-new adapter inside `PaymentGatewayRegistry.php` — no admin UI redesign is required.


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
