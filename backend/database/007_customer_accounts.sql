-- DENAVAND customer profile and address book persistence.
-- Apply after 000_core_identity.sql and 006_orders_discounts.sql.
CREATE TABLE IF NOT EXISTS customer_addresses (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(80) NOT NULL,
 province VARCHAR(100) NOT NULL,
 city VARCHAR(100) NOT NULL,
 address VARCHAR(1000) NOT NULL,
 postal_code CHAR(10) NOT NULL,
 is_default TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_customer_addresses_user(user_id,is_default,id),
 CONSTRAINT fk_customer_addresses_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
