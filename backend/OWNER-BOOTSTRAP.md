# First Owner Bootstrap (Shared Hosting)

This is a one-time recovery/bootstrap path for an empty DENAVAND identity database. It is not a normal account-registration route.

## Before enabling it

1. Confirm the intended production database has zero rows in `users`.
2. Back up the database.
3. Generate a cryptographically random 32-byte (64-hex-character) token on a trusted computer. Keep the token private.
4. Calculate the lowercase SHA-256 hex digest of that exact token.
5. In the server-only `config.php`, set:
   `security.owner_bootstrap_token_hash` to the digest. Never put the raw token in Git, the website source, or a public file.
6. Deploy the reviewed backend and the setup page over HTTPS.

PowerShell example:

```powershell
$bytes = New-Object byte[] 32
[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$token = [Convert]::ToHexString($bytes).ToLower()
$sha = [Security.Cryptography.SHA256]::Create()
$hash = [Convert]::ToHexString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($token))).ToLower()
"ONE-TIME TOKEN: $token"
"CONFIG HASH:    $hash"
```

## Create the owner

1. Open `https://YOUR-DOMAIN/pages/owner-setup.html`.
2. Enter the one-time token, owner mobile, display name, and a strong password (at least 12 characters with letters and digits).
3. Submit once. The endpoint only creates an owner while the `users` table is completely empty. A database advisory lock prevents two simultaneous first-owner creations.
4. After success, immediately remove `security.owner_bootstrap_token_hash` from the server `config.php` and delete `pages/owner-setup.html` and `js/owner-bootstrap.js` from the deployed site.

## Verify

- The owner row exists with role `owner`.
- Sign in through the normal admin login page.
- The login must send a real SMS OTP and require successful verification before issuing an admin session.
- If SMS is not configured, login must fail closed. Do not add a bypass or use a test OTP.

The endpoint is absent unless the token hash is configured, and it refuses provisioning once any user exists. No migration or destructive SQL is required.
