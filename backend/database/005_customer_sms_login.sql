-- DENAVAND: allow one-time SMS challenges for customer sign-in.
-- Safe for existing rows: adds an ENUM value without changing stored records.
ALTER TABLE auth_otp_challenges
  MODIFY purpose ENUM('register','password_reset','admin_login','customer_login') NOT NULL;
