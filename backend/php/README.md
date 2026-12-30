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
