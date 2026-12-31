# IPPanel Pattern SMS Configuration

DENAVAND uses IPPanel Edge API pattern sending for real OTP delivery.

## Private server configuration

In the server-only `config.php` (outside `public_html`), configure:

```php
'sms' => [
    'provider' => 'ippanel_pattern',
    'enabled' => true,
    'api_key' => 'PASTE_THE_IPPANEL_ACCESS_KEY_HERE',
    'sender' => '+983000505',
    'pattern_code' => 'PASTE_THE_APPROVED_PATTERN_CODE_HERE',
],
```

Use the sender number actually assigned/authorized for this IPPanel account. The sample `+983000505` follows the provider documentation and must be confirmed in the account's line management page before enabling delivery.

The API key is sent exactly as the `Authorization` header value (no `Bearer` prefix). Requests are sent to `https://edge.ippanel.com/v1/api/send` with `sending_type=pattern`, one E.164 recipient, and the six-digit OTP in `params.code`.

Never commit the API key or place it in public_html, frontend JavaScript, browser storage, or chat. Keep `enabled=false` until the approved pattern code and assigned sender number have both been verified. Do not run live SMS tests until the owner explicitly approves a test to a controlled phone number.

## Expected pattern

The approved pattern must contain the variable `%code%`. The provider call replaces it using `params: { "code": "123456" }`.

## Deployment note

This integration changes only the SMS provider adapter. It does not change OTP generation, hashing, expiry, rate limiting, challenge consumption, session creation, or role checks.
