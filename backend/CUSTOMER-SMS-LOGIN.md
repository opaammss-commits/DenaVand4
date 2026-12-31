# Customer SMS Sign-in

Customer sign-in uses a one-time SMS code; it does not issue a session after a phone number alone or from browser-side state.

## API flow

1. Request a code with `POST /api/auth/phone/request-otp` and `{"mobile":"09xxxxxxxxx","purpose":"customer_login"}`.
2. Verify it with `POST /api/auth/phone/verify-otp` and `{"mobile":"09xxxxxxxxx","purpose":"customer_login","code":"123456"}`.
3. The server consumes the challenge, confirms the account is an active `customer`, and issues the HttpOnly `denavand_session` cookie only after successful verification.
4. The browser restores the session through `GET /api/auth/me`. It never stores the session token in localStorage or sessionStorage.

Unknown, inactive, and non-customer numbers receive the same outward OTP-request response as a valid customer number, but no SMS is sent. Requests are rate-limited before the account lookup. Admin roles cannot use the customer-login flow; admin login continues to require the separate mandatory SMS 2FA flow.

## Database

For an existing installation, back up the database and apply `backend/database/005_customer_sms_login.sql` once. It only adds `customer_login` to the existing OTP-purpose ENUM and does not delete or rewrite user/session data. Fresh installations already include this purpose in `000_core_identity.sql`.

## SMS provider

The existing server-side SMS provider configuration must be enabled and valid. If SMS is disabled or delivery fails, the API fails closed; it never returns an OTP to the browser or creates a session.
