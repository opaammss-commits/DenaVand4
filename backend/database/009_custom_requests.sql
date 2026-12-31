-- DENAVAND custom product and bulk-order requests.
CREATE TABLE IF NOT EXISTS custom_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_code VARCHAR(24) NOT NULL,
    source_type ENUM('customization','bulk') NOT NULL DEFAULT 'customization',
    product_id VARCHAR(64) NOT NULL,
    product_title_snapshot VARCHAR(255) NOT NULL,
    product_code_snapshot VARCHAR(64) NOT NULL DEFAULT '',
    customer_user_id BIGINT UNSIGNED NULL,
    customer_name VARCHAR(120) NOT NULL,
    customer_phone VARCHAR(16) NOT NULL,
    details TEXT NOT NULL,
    quantity INT UNSIGNED NULL,
    note VARCHAR(1000) NOT NULL DEFAULT '',
    status ENUM('new','contacted','quoted','accepted','rejected','completed') NOT NULL DEFAULT 'new',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_custom_requests_code (request_code),
    KEY idx_custom_requests_status_created (status,created_at),
    KEY idx_custom_requests_phone_created (customer_phone,created_at),
    KEY idx_custom_requests_user_created (customer_user_id,created_at),
    CONSTRAINT fk_custom_requests_user FOREIGN KEY (customer_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS custom_request_rate_limits (
    bucket_hash CHAR(64) NOT NULL,
    window_started_at DATETIME NOT NULL,
    hit_count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket_hash),
    KEY idx_custom_request_rate_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
