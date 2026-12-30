-- DENAVAND orders, customer records, checkout configuration and server-authoritative discounts.
-- Apply after 000_core_identity.sql and 005_catalog.sql. No demo orders/coupons/prices are seeded.
CREATE TABLE IF NOT EXISTS customers (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user_id BIGINT UNSIGNED NULL,
 mobile VARCHAR(16) NOT NULL,
 display_name VARCHAR(120) NOT NULL,
 email VARCHAR(191) NULL,
 province VARCHAR(100) NULL,
 city VARCHAR(100) NULL,
 address VARCHAR(1000) NULL,
 postal_code CHAR(10) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 last_order_at DATETIME NULL,
 PRIMARY KEY(id),
 UNIQUE KEY uq_customers_mobile(mobile),
 UNIQUE KEY uq_customers_user(user_id),
 KEY idx_customers_name(display_name),
 CONSTRAINT fk_customers_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
 id VARCHAR(64) NOT NULL,
 idempotency_key VARCHAR(128) NOT NULL,
 customer_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NULL,
 customer_name VARCHAR(120) NOT NULL,
 customer_mobile VARCHAR(16) NOT NULL,
 customer_email VARCHAR(191) NULL,
 province VARCHAR(100) NOT NULL,
 city VARCHAR(100) NOT NULL,
 shipping_address VARCHAR(1000) NOT NULL,
 postal_code CHAR(10) NOT NULL,
 customer_note VARCHAR(1000) NULL,
 shipping_method ENUM('post','courier') NOT NULL,
 shipping_cost_toman BIGINT UNSIGNED NOT NULL DEFAULT 0,
 subtotal_toman BIGINT UNSIGNED NOT NULL,
 discount_toman BIGINT UNSIGNED NOT NULL DEFAULT 0,
 total_toman BIGINT UNSIGNED NOT NULL,
 total_quantity INT UNSIGNED NOT NULL,
 currency CHAR(3) NOT NULL DEFAULT 'IRT',
 status ENUM('pending_payment','paid','processing','ready_to_ship','shipped','delivered','cancelled','refunded') NOT NULL DEFAULT 'pending_payment',
 payment_status ENUM('unpaid','pending','paid','failed','cancelled','refunded') NOT NULL DEFAULT 'unpaid',
 payment_method VARCHAR(64) NOT NULL,
 payment_gateway_id BIGINT UNSIGNED NULL,
 payment_reference_id VARCHAR(191) NULL,
 manual_payment_reference VARCHAR(191) NULL,
 paid_amount_irr BIGINT UNSIGNED NULL,
 paid_at DATETIME NULL,
 discount_snapshot JSON NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 UNIQUE KEY uq_orders_idempotency(idempotency_key),
 UNIQUE KEY uq_orders_manual_payment_reference(manual_payment_reference),
 KEY idx_orders_customer(customer_id,created_at),
 KEY idx_orders_user(user_id,created_at),
 KEY idx_orders_mobile(customer_mobile,created_at),
 KEY idx_orders_status(status,payment_status,created_at),
 CONSTRAINT fk_orders_customer FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
 CONSTRAINT fk_orders_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_orders_gateway FOREIGN KEY(payment_gateway_id) REFERENCES payment_gateways(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 order_id VARCHAR(64) NOT NULL,
 product_id VARCHAR(64) NOT NULL,
 product_code VARCHAR(64) NOT NULL,
 product_title VARCHAR(200) NOT NULL,
 variant_key VARCHAR(500) NOT NULL,
 variant_json JSON NOT NULL,
 quantity SMALLINT UNSIGNED NOT NULL,
 unit_price_toman BIGINT UNSIGNED NOT NULL,
 line_subtotal_toman BIGINT UNSIGNED NOT NULL,
 line_discount_toman BIGINT UNSIGNED NOT NULL DEFAULT 0,
 line_total_toman BIGINT UNSIGNED NOT NULL,
 inventory_state ENUM('none','reserved','committed','released') NOT NULL DEFAULT 'none',
 product_snapshot JSON NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_order_items_order(order_id),
 KEY idx_order_items_product(product_id),
 CONSTRAINT fk_order_items_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE,
 CONSTRAINT fk_order_items_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_status_history (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 order_id VARCHAR(64) NOT NULL,
 old_status VARCHAR(32) NULL,
 new_status VARCHAR(32) NOT NULL,
 note VARCHAR(500) NULL,
 actor_user_id BIGINT UNSIGNED NULL,
 ip_address VARCHAR(45) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_order_history(order_id,created_at),
 CONSTRAINT fk_order_history_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE,
 CONSTRAINT fk_order_history_actor FOREIGN KEY(actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_campaigns (
 id VARCHAR(64) NOT NULL,
 title VARCHAR(160) NOT NULL,
 application ENUM('coupon','automatic') NOT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 0,
 priority SMALLINT UNSIGNED NOT NULL DEFAULT 10,
 config_json JSON NOT NULL,
 used_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
 total_discount_toman BIGINT UNSIGNED NOT NULL DEFAULT 0,
 orders_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
 created_by BIGINT UNSIGNED NULL,
 updated_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_discount_active(is_active,application,priority),
 CONSTRAINT fk_discount_created_by FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_discount_updated_by FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_coupons (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 campaign_id VARCHAR(64) NOT NULL,
 code VARCHAR(64) NOT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 max_usage BIGINT UNSIGNED NOT NULL DEFAULT 0,
 used_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 UNIQUE KEY uq_discount_coupon_code(code),
 KEY idx_discount_coupon_campaign(campaign_id,is_active),
 CONSTRAINT fk_discount_coupon_campaign FOREIGN KEY(campaign_id) REFERENCES discount_campaigns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_redemptions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 order_id VARCHAR(64) NOT NULL,
 campaign_id VARCHAR(64) NOT NULL,
 coupon_code VARCHAR(64) NULL,
 customer_id BIGINT UNSIGNED NOT NULL,
 customer_mobile VARCHAR(16) NOT NULL,
 discount_toman BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 UNIQUE KEY uq_discount_redemption_order_campaign(order_id,campaign_id),
 KEY idx_discount_redemption_customer(campaign_id,customer_id,created_at),
 KEY idx_discount_redemption_mobile(campaign_id,customer_mobile,created_at),
 CONSTRAINT fk_discount_redemption_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE,
 CONSTRAINT fk_discount_redemption_campaign FOREIGN KEY(campaign_id) REFERENCES discount_campaigns(id) ON DELETE RESTRICT,
 CONSTRAINT fk_discount_redemption_customer FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discount_settings (
 id TINYINT UNSIGNED NOT NULL,
 settings_json JSON NOT NULL,
 updated_by BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 CONSTRAINT chk_discount_settings_singleton CHECK(id=1),
 CONSTRAINT fk_discount_settings_actor FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS checkout_settings (
 id TINYINT UNSIGNED NOT NULL,
 is_configured TINYINT(1) NOT NULL DEFAULT 0,
 shipping_cost_toman BIGINT UNSIGNED NULL,
 free_shipping_threshold_toman BIGINT UNSIGNED NULL,
 courier_extra_toman BIGINT UNSIGNED NULL,
 allow_guest_checkout TINYINT(1) NOT NULL DEFAULT 1,
 manual_transfer_enabled TINYINT(1) NOT NULL DEFAULT 0,
 manual_transfer_instructions VARCHAR(1000) NULL,
 updated_by BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 CONSTRAINT chk_checkout_settings_singleton CHECK(id=1),
 CONSTRAINT fk_checkout_settings_actor FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO discount_settings(id,settings_json) VALUES(1,JSON_OBJECT(
 'allowStacking',false,'maxStackedDiscounts',2,'stackMode','sequential','preventAlreadyDiscounted',true
));
INSERT IGNORE INTO checkout_settings(id,is_configured,allow_guest_checkout) VALUES(1,0,1);

CREATE TABLE IF NOT EXISTS product_inventory_movements (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 product_id VARCHAR(64) NOT NULL,
 order_id VARCHAR(64) NOT NULL,
 order_item_id BIGINT UNSIGNED NOT NULL,
 movement_type ENUM('order_reserve','order_release') NOT NULL,
 quantity_delta INT NOT NULL,
 actor_user_id BIGINT UNSIGNED NULL,
 note VARCHAR(255) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_inventory_movement_product(product_id,created_at),
 KEY idx_inventory_movement_order(order_id,created_at),
 CONSTRAINT fk_inventory_movement_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE RESTRICT,
 CONSTRAINT fk_inventory_movement_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE,
 CONSTRAINT fk_inventory_movement_item FOREIGN KEY(order_item_id) REFERENCES order_items(id) ON DELETE CASCADE,
 CONSTRAINT fk_inventory_movement_actor FOREIGN KEY(actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
