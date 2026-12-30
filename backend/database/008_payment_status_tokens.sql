-- Short-lived bearer tokens for privacy-safe payment result polling, including guest checkout.
ALTER TABLE payment_transactions
 ADD COLUMN status_token_hash CHAR(64) NULL AFTER idempotency_key,
 ADD COLUMN status_token_expires_at DATETIME NULL AFTER status_token_hash,
 ADD KEY idx_payment_status_token(status_token_hash,status_token_expires_at);
