-- ============================================================================
-- DENAVAND — Catalog Persistence
-- Migration: 005_catalog.sql
-- MySQL 8.0+ / MariaDB 10.6+, InnoDB, utf8mb4.
-- Additive migration: creates catalog tables only.
-- Prices are stored in Toman; JSON columns preserve product variations and SEO.
-- ============================================================================

CREATE TABLE IF NOT EXISTS categories (
  id VARCHAR(64) NOT NULL,
  slug VARCHAR(191) NOT NULL,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(600) NULL,
  image_url VARCHAR(1000) NULL,
  layout_class VARCHAR(64) NOT NULL DEFAULT 'cat-tile--std',
  parent_id VARCHAR(64) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  filter_attributes JSON NOT NULL,
  art_preset VARCHAR(100) NULL,
  seo_json JSON NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_slug (slug),
  KEY idx_categories_parent_order (parent_id,is_active,sort_order),
  CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id) REFERENCES categories(id) ON DELETE RESTRICT,
  CONSTRAINT fk_categories_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_categories_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id VARCHAR(64) NOT NULL,
  code VARCHAR(64) NOT NULL,
  slug VARCHAR(191) NOT NULL,
  title VARCHAR(200) NOT NULL,
  category_id VARCHAR(64) NOT NULL,
  material VARCHAR(64) NULL,
  material_label VARCHAR(160) NULL,
  product_type VARCHAR(120) NULL,
  price_toman BIGINT UNSIGNED NOT NULL,
  old_price_toman BIGINT UNSIGNED NULL,
  stock INT UNSIGNED NOT NULL DEFAULT 0,
  is_available TINYINT(1) NOT NULL DEFAULT 0,
  is_featured TINYINT(1) NOT NULL DEFAULT 0,
  is_new TINYINT(1) NOT NULL DEFAULT 0,
  is_best_seller TINYINT(1) NOT NULL DEFAULT 0,
  is_customizable TINYINT(1) NOT NULL DEFAULT 0,
  masonry_ratio VARCHAR(32) NULL,
  image_url VARCHAR(1000) NULL,
  art_preset VARCHAR(100) NULL,
  gallery_json JSON NOT NULL,
  dimensions VARCHAR(255) NULL,
  weight VARCHAR(120) NULL,
  colors_json JSON NOT NULL,
  sizes_json JSON NOT NULL,
  size_prices_json JSON NOT NULL,
  collections_json JSON NOT NULL,
  description TEXT NULL,
  shipping_note TEXT NULL,
  ready_to_ship TINYINT(1) NOT NULL DEFAULT 0,
  shipping_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  seo_json JSON NULL,
  sort_order INT NOT NULL DEFAULT 0,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_code (code),
  UNIQUE KEY uq_products_slug (slug),
  KEY idx_products_catalog (is_active,deleted_at,category_id,sort_order),
  KEY idx_products_featured (is_active,is_featured,is_new,is_best_seller),
  KEY idx_products_price (is_active,price_toman),
  KEY idx_products_updated (updated_at),
  CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT,
  CONSTRAINT fk_products_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_products_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Initial category records only. Products are intentionally not seeded with demo
-- inventory or prices; the owner can import/create the real catalog through admin.
INSERT IGNORE INTO categories
(id,slug,name,description,image_url,layout_class,parent_id,sort_order,filter_attributes,art_preset,is_active)
VALUES
('wall-art','wall-art','تابلو و دیوارکوب','آثار دیواری چندلایه با الهام از معماری هخامنشی و خطوط کوهستان، برش دقیق لیزری روی چوب گردو و اکریلیک مات.','/src/assets/images/hero_denavand_wall_art_1798132419759.jpg','cat-tile--wide',NULL,1,JSON_ARRAY('dimensions','material','style'),NULL,1),
('plaques','plaques','پلاک‌های چوبی','پلاک‌های هنری با حکاکی لیزری، ترکیب برنج آنتیک و چوب طبیعی برای فضاهای معماری و ورودی.','/src/assets/images/product_wall_art_persepolis_1798132419761.jpg','cat-tile--tall',NULL,2,JSON_ARRAY('material','personalized'),NULL,1),
('candle-holders','candle-holders','جاشمعی','جاشمعی‌های مینیمال از چوب گردوی تراش‌خورده و اکریلیک دودی با نقوش هندسی ایرانی.','/src/assets/images/product_candle_holder_set_1798132420420.jpg','cat-tile--std',NULL,3,JSON_ARRAY('material','setSize'),NULL,1),
('key-holders','key-holders','جاکلیدی دیواری','نظم‌دهنده‌های دیواری ورودی با طاقچه ظریف و پین‌های برنجی، حکاکی شده با خط‌الرأس دماوند.','/src/assets/images/product_key_holder_arch_1798132420560.jpg','cat-tile--std',NULL,4,JSON_ARRAY('material','mountType'),NULL,1),
('incense-holders','incense-holders','عودسوز','عودسوزهای معماری از چوب گردو و سینی اکریلیک دودی برای لحظه‌های آرامش و رایحه.','/src/assets/images/product_incense_holder_walnut_1798132422851.jpg','cat-tile--std',NULL,5,JSON_ARRAY('material','form'),NULL,1),
('personalized','personalized','هدیه و سفارشی','آثار شخصی‌سازی‌شده با حکاکی نام، تاریخ یا طراحی اختصاصی برای هدیه‌های ماندگار.','/src/assets/images/craftsmanship_laser_workshop_1798132422363.jpg','cat-tile--wide',NULL,6,JSON_ARRAY('personalized','material'),NULL,1),
('home-decor','home-decor','اکسسوری دکوراتیو','تندیس‌ها و آبجکت‌های رومیزی از ترکیب پلای‌وود، MDF روکش‌دار و اکریلیک شفاف و مات.','', 'cat-tile--half',NULL,7,JSON_ARRAY('material','style'),'column-study',1),
('desk-accessories','desk-accessories','لوازم کاربردی چوبی','استندها، زیرلیوانی‌های هندسی و نظم‌دهنده‌های دقیق میز کار با پرداخت دست‌ساز.','', 'cat-tile--half',NULL,8,JSON_ARRAY('material','setSize'),'grid-coasters',1);
