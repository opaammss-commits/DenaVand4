# DENAVAND × LaserCalc Integration Specification (API v1)

This document defines the server-side integration contract between the **DENAVAND (دِناوند)** e-commerce backend (PHP 8.2+ / MySQL or MariaDB on shared hosting) and the **LaserCalc** Windows desktop application (Tauri + SQLite).

> **Important Status Note:** This repository implements the **DENAVAND side** of the integration (database migration, PHP 8.2+ services & controllers, admin panel UI, and API client). No LaserCalc desktop installation is connected yet. Do not claim live connectivity until a real desktop build completes pairing and exchanges verified requests.

---

## 1. Architecture & Shared-Hosting Constraints

```text
LaserCalc Desktop (Tauri + SQLite)
        |
        |  HTTPS REST API (/api/v1/lasercalc/*)
        v
DENAVAND PHP 8.2+ Backend (no Node.js, Docker, SSH, or Composer)
        |
        v
DENAVAND MySQL 8.0+ / MariaDB 10.6+
```

- **Strict Database Isolation:** LaserCalc must **never** connect directly to the DENAVAND MySQL/MariaDB database. All communication goes through `/api/v1/lasercalc/*`.
- **Versioning:** Current version is `v1` (`/api/v1/`). Additive fields are backward compatible; breaking changes require `/api/v2/`.
- **Sync Model:** Configurable polling (no WebSockets or daemon processes required on shared hosting).

---

## 2. Deployment Setup (Shared Hosting PHP 8.2+)

1. Run `/backend/database/004_lasercalc_integration.sql` against your existing DENAVAND MySQL/MariaDB database.
   - Rollback reference (manual/destructive): `/backend/database/004_lasercalc_integration_rollback.sql`.
2. Configure two **server-only** environment variables (never expose to frontend or `VITE_*`):
   - `DENAVAND_LASERCALC_TOKEN_PEPPER` — base64-encoded 32+ random bytes (`php -r "echo base64_encode(random_bytes(32)) . PHP_EOL;"`).
   - `DENAVAND_LASERCALC_STORAGE_DIR` — absolute directory strictly **outside** `public_html` / `DOCUMENT_ROOT`.
3. Include `/backend/php/LaserCalc/autoload.php` and dispatch requests using `/backend/php/Http/lasercalc_routes_example.php`, passing:
   - Existing `PDO` instance
   - Existing admin RBAC guard callable (`owner`, `order_manager`, `customer_support` with mandatory SMS 2FA enforcement)
   - Existing CSRF / Same-Origin guard for admin cookie mutations
   - Domain provider callbacks for products, orders, minimized customers, order production status updates, and online sales summary.

### RBAC Permissions
| Permission | Recommended Roles | Scope |
|---|---|---|
| `lasercalc.view` | `owner`, `order_manager`, `customer_support` (limited) | View dashboard, devices, sync status, logs |
| `lasercalc.manage` | `owner` | Enable/disable integration, edit server config |
| `lasercalc.devices.manage` | `owner` | Generate pairing codes, disable/enable/revoke devices |
| `lasercalc.sync.manage` | `owner`, `order_manager` | Trigger, pause, resume, retry sync jobs |
| `lasercalc.conflicts.resolve` | `owner`, `order_manager` | Resolve reviewable conflicts |
| `lasercalc.financial.view` | `owner` | View combined financial summary |
| `lasercalc.files.manage` | `owner`, `order_manager` | Authenticated workshop file access |

---

## 3. Authentication & Device Pairing Flow

1. Admin opens **«اتصال به LaserCalc» → «مدیریت دستگاه‌ها»** and clicks **«ایجاد کد جفت‌سازی»**.
2. Server generates a single-use code (`DNV-XXXX-XXXX`, default 10 min TTL), stores only its **HMAC-SHA256 hash**, and displays it once.
3. LaserCalc Desktop calls `POST /api/v1/lasercalc/auth/pair`:
   ```json
   {
     "pairingCode": "DNV-XXXX-XXXX",
     "deviceName": "Workshop Laser PC 1",
     "hostname": "DESKTOP-LC01",
     "osInfo": "Windows 11 x64",
     "appVersion": "1.0.0"
   }
   ```
4. Response (`201 Created`):
   ```json
   {
     "ok": true,
     "device": {
       "id": 1,
       "deviceUid": "lcdev_...",
       "deviceName": "Workshop Laser PC 1",
       "appVersion": "1.0.0",
       "status": "active"
     },
     "auth": {
       "tokenType": "Bearer",
       "accessToken": "dnv_lc_at_...",
       "accessTokenExpiresAt": "2026-12-30 12:00:00Z",
       "refreshToken": "dnv_lc_rt_...",
       "refreshTokenExpiresAt": "2027-01-29 11:00:00Z",
       "expiresIn": 3600
     }
   }
   ```
5. Pairing code is atomically invalidated. Tokens are stored hashed server-side; LaserCalc should store them in Windows Credential Manager / DPAPI (never plaintext config files).
6. Refresh via `POST /api/v1/lasercalc/auth/refresh` with `{ "refreshToken": "..." }`. Refresh tokens are **single-use rotated**; presenting a rotated refresh token triggers automatic family revocation.
7. Mutating device requests require replay-protection headers:
   - `Authorization: Bearer <accessToken>`
   - `X-Denavand-Timestamp: <unix_epoch_seconds>` (server validates ±300s skew)
   - `X-Denavand-Nonce: <unique_16_to_128_char_token>` (stored briefly per device)

---

## 4. Authoritative Data Boundaries & Conflict Rules

| Domain | Authoritative System | Rule |
|---|---|---|
| Product selling price (`products.price`) | **DENAVAND** | Locked (`denavand_wins`). LaserCalc may only submit separate cost proposals via `/products/cost-proposals`. |
| Product publication | **DENAVAND** | Locked. LaserCalc cannot auto-publish products. |
| Online payment & refund status | **DENAVAND** | Locked. Attempts to submit `paymentStatus`, `refundStatus`, or `paidAmount` return `403`. |
| Customer passwords / OTPs / tokens | **DENAVAND** | Never exported to LaserCalc. |
| Workshop production progress | **LaserCalc** | Mapped through allowlisted server status map (`pending`, `processing`, `ready_to_ship`, `shipped`, `on_hold`). |
| Workshop production/material costs & expenses | **LaserCalc** | Stored in `integration_workshop_financials`, strictly separate from customer payments. |
| Inventory quantities | **Manual Review** | Submitted as explicit signed deltas (`operationId`, `entityKind`, `entityRef`, `quantityDelta`, `reason`). Never silently overwritten. |

---

## 5. Desktop API Endpoints (`/api/v1/lasercalc/*`)

| Method | Path | Auth | Idempotency | Purpose |
|---|---|---|---|---|
| `POST` | `/auth/pair` | Pairing code | Single-use code | Exchange temp code for device identity + tokens |
| `POST` | `/auth/refresh` | Refresh token | Single-use rotation | Rotate access & refresh tokens |
| `GET` | `/device/me` | Bearer | N/A | Device identity, server UTC time, active sync capabilities |
| `POST` | `/device/disconnect` | Bearer | Safe | Revoke current token family |
| `GET` | `/products?cursor=&limit=` | Bearer | Cursor | Incremental product catalog pull |
| `POST` | `/products/cost-proposals` | Bearer + Replay | `operationId` | Submit production cost & suggested price for admin review |
| `GET` | `/orders?cursor=&limit=` | Bearer | Cursor | Incremental order pull |
| `POST` | `/orders/production-status` | Bearer + Replay | `operationId` | Submit production stage update (mapped server-side) |
| `GET` | `/customers?cursor=&limit=` | Bearer | Cursor | Minimized customer pull (disabled by default) |
| `POST` | `/inventory/adjustments` | Bearer + Replay | `operationId` | Submit explicit inventory/material delta |
| `POST` | `/financials/workshop-entries` | Bearer + Replay | `operationId` | Submit workshop cost/expense entry |
| `GET` | `/financials/summary` | Bearer | N/A | Combined financial view (separate authoritative sources) |
| `POST` | `/files` | Bearer + Replay | Multipart | Upload `jpg/jpeg/png/webp/pdf/dxf` outside web root |
| `GET` | `/files/{fileUid}` | Bearer | N/A | Authenticated attachment download (`nosniff`) |

### Standard Error Format
```json
{
  "ok": false,
  "code": "AUTH_OR_POLICY_ERROR",
  "message": "پیام خطای امن بدون افشای اطلاعات داخلی سرور."
}
```
Common status codes: `401` (invalid/expired token), `403` (disabled module, revoked device, or forbidden override), `409` (replayed nonce), `422` (validation error), `429` (rate limit exceeded), `503` (integration disabled or private storage path missing).

---

## 6. Schema Mapping Summary

- **Order status mapping (default):**
  `queued → pending`, `design_review/cutting/engraving/assembly/quality_check → processing`, `ready_to_ship/completed → ready_to_ship`, `on_hold → on_hold`.
- **Inventory adjustment payload:**
  `{ "operationId": "op-...", "entityKind": "product|material", "entityRef": "SKU-or-ID", "quantityDelta": -2.5, "unit": "sheet", "reason": "order_cut", "sourceTimestamp": "2026-12-30T10:00:00Z" }`
- **Customer minimization:** returns only `id`, `fullName`, `city`, `province`, `phoneForShipping`, `updatedAt`.

---

## 7. Remaining Work on LaserCalc Desktop Side (Out of Scope Here)

1. Implement Windows DPAPI / Credential Manager token storage.
2. Implement pairing UI that submits the temporary `DNV-XXXX-XXXX` code to `/api/v1/lasercalc/auth/pair`.
3. Implement SQLite sync queue with persistent `operationId` generation, cursor tracking, retry backoff, and `X-Denavand-Timestamp` / `X-Denavand-Nonce` headers.
4. Implement automatic token refresh handling on `401` responses.
5. Do not attempt to modify online selling prices or payment states from the desktop client.

---

## 8. راهنمای فارسی مدیر (نحوه کار با پنل «اتصال به LaserCalc»)

1. **پیش‌نیاز سرور:** پس از استقرار کد PHP و اجرای فایل SQL مهاجرت (`004_lasercalc_integration.sql`) و تنظیم دو متغیر محیطی `DENAVAND_LASERCALC_TOKEN_PEPPER` و `DENAVAND_LASERCALC_STORAGE_DIR`، بخش «اتصال به LaserCalc» مستقیماً به داده‌های واقعی پایگاه‌داده متصل می‌شود.
2. **فعال‌سازی:** در تب **«پیکربندی»** گزینه فعال‌سازی کلی را روشن کرده و مدت اعتبار کد جفت‌سازی، سقف حجم فایل و مدت نگهداری گزارش‌ها را ذخیره کنید.
3. **جفت‌سازی سیستم کارگاه:** در تب **«مدیریت دستگاه‌ها»** روی **«ایجاد کد جفت‌سازی»** بزنید، نام سیستم کارگاه را وارد کنید و کد موقت را (که فقط یک‌بار نمایش داده می‌شود) در برنامه دسکتاپ LaserCalc وارد نمایید.
4. **لغو یا توقف دسترسی:** در صورت مفقود شدن سیستم یا خروج اپراتور، بلافاصله از دکمه **«لغو دسترسی»** استفاده کنید تا تمام توکن‌های آن دستگاه در لحظه باطل شوند.
5. **همگام‌سازی و حل تعارض:** در تب **«تنظیمات همگام‌سازی»** می‌توانید هر بخش (محصولات، سفارش‌ها، مشتریان حداقلی، موجودی، وضعیت تولید، مالی و فایل‌ها) را مستقل فعال/غیرفعال کنید، همگام‌سازی را موقتاً متوقف یا از سر بگیرید، وظایف ناموفق را مجدداً اجرا کنید و تعارض‌های باز را بررسی نمایید.
6. **کنترل قیمت و پرداخت:** قیمت فروش محصولات و وضعیت پرداخت/بازپرداخت سفارش‌ها همیشه منحصراً در اختیار دِناوند است و LaserCalc نمی‌تواند آن‌ها را به‌طور خودکار تغییر دهد.
7. **بررسی امنیت:** در تب **«گزارش فعالیت‌ها»** می‌توانید تمام تلاش‌های احراز هویت، اتصال‌ها، تعارض‌ها و اقدامات مدیران را جستجو و فیلتر کنید (بدون ثبت رمز عبور، OTP یا توکن).
