# IPPanel Pattern SMS Configuration

DENAVAND uses IPPanel Edge API pattern sending for real OTP delivery.

## Private server configuration

In the server-only `config.php` (outside `public_html`), configure:

```php
'sms' => [
    'provider' => 'ippanel_pattern',
    'enabled' => false, // Enable only after deployment prerequisites and owner approval
    'api_key' => 'ENTER_THE_IPPANEL_ACCESS_KEY_PRIVATELY',
    'sender' => '+983000505',
    'pattern_code' => 'fmtpjg7lhgyc996',
],
```

The account owner confirmed that sender line `3000505` is active and assigned in the IPPanel line-management panel. The approved DENAVAND pattern code is `fmtpjg7lhgyc996`.

The API key is sent exactly as the `Authorization` header value (no `Bearer` prefix). Requests are sent to `https://edge.ippanel.com/v1/api/send` with `sending_type=pattern`, one E.164 recipient, and the six-digit OTP in `params.code`.

Never commit the API key or place it in `public_html`, frontend JavaScript, browser storage, or chat. Keep `enabled=false` until the prerequisite authentication and owner-bootstrap changes are deployed and a controlled live test is explicitly approved by the owner.

## Expected pattern

The approved pattern text is:

`دِناوند؛ خوش آمدید. کد تأیید ورود شما: %code%`

The provider call replaces `%code%` using `params: { "code": "123456" }`.

## Deployment note

This integration changes only the SMS provider adapter. It does not change OTP generation, hashing, expiry, rate limiting, challenge consumption, session creation, or role checks. A successful provider response confirms acceptance by IPPanel, not handset delivery.
