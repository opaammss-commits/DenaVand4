#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$ROOT/release"
STAGE="$OUT/stage"

if [[ ! -d "$ROOT/dist" ]]; then
  echo "dist/ is missing. Run npm run build first." >&2
  exit 1
fi
command -v zip >/dev/null || { echo "zip is required." >&2; exit 1; }

rm -rf "$OUT"
mkdir -p "$STAGE/public_html/api" "$STAGE/private_backend/php" "$OUT"

# Public storefront (Vite multi-page production build).
cp -a "$ROOT/dist/." "$STAGE/public_html/"

cat > "$STAGE/public_html/.htaccess" <<'HTACCESS'
Options -Indexes
DirectoryIndex index.html
RewriteEngine On

# Route API requests through the single PHP front controller.
RewriteCond %{REQUEST_URI} ^/api/
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^api/.*$ api/index.php [QSA,L]

# Never expose dotfiles, configuration, database dumps, archives or source notes.
<FilesMatch "^(\.|.*\.(env|ini|log|sql|md|dist|bak|zip))$">
  Require all denied
</FilesMatch>

<IfModule mod_headers.c>
  Header always set X-Content-Type-Options "nosniff"
  Header always set Referrer-Policy "strict-origin-when-cross-origin"
  Header always set X-Frame-Options "DENY"
</IfModule>
HTACCESS

cat > "$STAGE/public_html/api/index.php" <<'PHP'
<?php
declare(strict_types=1);

header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

$privateRoot = dirname(__DIR__, 2) . '/private_backend/php';
try {
    $kernel = require $privateRoot . '/bootstrap.php';
    $kernel['router']->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
} catch (Throwable) {
    if (is_file($privateRoot . '/autoload.php')) {
        require_once $privateRoot . '/autoload.php';
    }
    if (class_exists(\Denavand\Http\Router::class)) {
        \Denavand\Http\Router::json(503, [
            'ok' => false,
            'code' => 'SERVICE_UNAVAILABLE',
            'message' => 'سرویس موقتاً در دسترس نیست.',
        ]);
    } else {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"code":"SERVICE_UNAVAILABLE"}';
    }
}
PHP

# Keep application source outside the web document root.
cp -a "$ROOT/backend/php/." "$STAGE/private_backend/php/"
rm -rf "$STAGE/private_backend/php/tests" "$STAGE/private_backend/php/public"
cp "$ROOT/config.example.php" "$STAGE/private_backend/config.example.php"
cp "$ROOT/docs/INSTALL-fa.md" "$STAGE/private_backend/INSTALL-fa.md"
cp "$ROOT/backend/php/README.md" "$STAGE/private_backend/README.md"

# Build one ordered, fresh-install schema. Rollback scripts are intentionally excluded.
: > "$OUT/database.sql"
for migration in \
  000_core_identity.sql \
  001_payment_gateways.sql \
  002_support_assistant.sql \
  003_site_homepage_settings.sql \
  004_lasercalc_integration.sql \
  005_catalog.sql \
  006_orders_discounts.sql \
  007_customer_accounts.sql \
  008_payment_status_tokens.sql
do
  printf '\n-- ===== %s =====\n' "$migration" >> "$OUT/database.sql"
  cat "$ROOT/backend/database/$migration" >> "$OUT/database.sql"
  printf '\n' >> "$OUT/database.sql"
done

(
  cd "$STAGE"
  zip -qr "$OUT/public_html.zip" public_html private_backend
)

# Basic package sanity checks.
unzip -t "$OUT/public_html.zip" >/dev/null
grep -q "CREATE TABLE IF NOT EXISTS users" "$OUT/database.sql"
grep -q "CREATE TABLE IF NOT EXISTS payment_transactions" "$OUT/database.sql"
grep -q "CREATE TABLE IF NOT EXISTS orders" "$OUT/database.sql"
grep -q "CREATE TABLE IF NOT EXISTS integration_devices" "$OUT/database.sql"

echo "Created:"
ls -lh "$OUT/public_html.zip" "$OUT/database.sql"
