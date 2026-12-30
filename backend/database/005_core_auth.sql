-- DENAVAND core identity, sessions and SMS verification
-- MySQL 8.0+ / MariaDB 10.6+, InnoDB, utf8mb4. Apply once after backup.
CREATE TABLE IF NOT EXISTS users (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 mobile VARCHAR(16) NOT NULL,
 password_hash VARCHAR(255) NOT NULL,
 display_name VARCHAR(120) NULL,
 role ENUM('owner','customer_support','order_manager','customer') NOT NULL DEFAULT 'customer',
 phone_verified TINYINT(1) NOT NULL DEFAULT 0,
 status ENUM('active','disabled','locked') NOT NULL DEFAULT 'active',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_users_mobile(mobile), KEY idx_users_role_status(role,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS auth_otps (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 mobile VARCHAR(16) NOT NULL,
 purpose ENUM('register','reset_password','admin_login') NOT NULL,
 code_hash VARCHAR(255) NOT NULL,
 attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
 expires_at DATETIME NOT NULL,
 consumed_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), KEY idx_auth_otp_lookup(mobile,purpose,consumed_at,expires_at), KEY idx_auth_otp_created(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS auth_sessions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user_id BIGINT UNSIGNED NOT NULL,
 token_hash CHAR(64) NOT NULL,
 csrf_hash CHAR(64) NOT NULL,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_auth_session_token(token_hash), KEY idx_auth_session_user(user_id,revoked_at,expires_at),
 CONSTRAINT fk_auth_session_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_rate_limits (
 bucket_key CHAR(64) NOT NULL,
 window_start DATETIME NOT NULL,
 hit_count INT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(bucket_key), KEY idx_auth_rate_window(window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
