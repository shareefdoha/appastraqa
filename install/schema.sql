-- KNZ Quotations - MySQL schema (MySQL 5.7+ / MariaDB 10.3+)
-- The installer runs this file automatically. Statements are idempotent.

CREATE TABLE IF NOT EXISTS knz_users (
  seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id VARCHAR(64) NOT NULL,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(160) NOT NULL,
  mobile VARCHAR(40) NOT NULL DEFAULT '',
  role ENUM('Admin','Sales','Viewer') NOT NULL DEFAULT 'Sales',
  role_id VARCHAR(64) DEFAULT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  permissions TEXT DEFAULT NULL,
  password_hash VARCHAR(255) DEFAULT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  reset_requested_at VARCHAR(40) DEFAULT NULL,
  temp_password_at DATETIME DEFAULT NULL,
  last_login_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (seq),
  UNIQUE KEY uq_users_id (id),
  UNIQUE KEY uq_users_email (email),
  KEY ix_users_role_id (role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom roles: modules a role can open ({"open":[...],"viewOnly":[...]}) and actions it may take.
-- The built-in Sales and Viewer roles are stored here only after they are edited.
CREATE TABLE IF NOT EXISTS knz_roles (
  seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id VARCHAR(64) NOT NULL,
  name VARCHAR(80) NOT NULL,
  modules TEXT,
  actions TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (seq),
  UNIQUE KEY uq_roles_id (id),
  UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS knz_customers (
  seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id VARCHAR(64) NOT NULL,
  company VARCHAR(250) NOT NULL,
  address TEXT,
  contact VARCHAR(150) NOT NULL DEFAULT '',
  email VARCHAR(254) NOT NULL DEFAULT '',
  phone VARCHAR(60) NOT NULL DEFAULT '',
  contact2 VARCHAR(150) NOT NULL DEFAULT '',
  email2 VARCHAR(254) NOT NULL DEFAULT '',
  phone2 VARCHAR(60) NOT NULL DEFAULT '',
  trn VARCHAR(40) NOT NULL DEFAULT '',
  payment_terms VARCHAR(250) NOT NULL DEFAULT '',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (seq),
  UNIQUE KEY uq_customers_id (id),
  KEY ix_customers_company (company(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS knz_products (
  seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id VARCHAR(64) NOT NULL,
  code VARCHAR(80) NOT NULL,
  name VARCHAR(250) NOT NULL,
  specs TEXT,
  brand VARCHAR(120) NOT NULL DEFAULT '',
  product_group VARCHAR(120) NOT NULL DEFAULT '',
  origin VARCHAR(120) NOT NULL DEFAULT '',
  unit VARCHAR(30) NOT NULL DEFAULT '',
  price DECIMAL(16,4) NOT NULL DEFAULT 0,
  category VARCHAR(20) DEFAULT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  description MEDIUMTEXT,
  datasheet_file VARCHAR(80) NOT NULL DEFAULT '',
  datasheet_name VARCHAR(255) NOT NULL DEFAULT '',
  datasheet_size INT UNSIGNED NOT NULL DEFAULT 0,
  video_url VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (seq),
  UNIQUE KEY uq_products_id (id),
  UNIQUE KEY uq_products_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quotations keep their searchable fields in columns and the complete
-- document (items, terms, option groups, revision history) as JSON.
CREATE TABLE IF NOT EXISTS knz_quotations (
  seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id VARCHAR(64) NOT NULL,
  number VARCHAR(190) NOT NULL,
  quote_date VARCHAR(10) NOT NULL DEFAULT '',
  customer_id VARCHAR(64) NOT NULL DEFAULT '',
  status VARCHAR(30) NOT NULL DEFAULT 'Draft',
  follow_up_date VARCHAR(10) NOT NULL DEFAULT '',
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  payload MEDIUMTEXT NOT NULL,
  created_by VARCHAR(64) DEFAULT NULL,
  updated_by VARCHAR(64) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (seq),
  UNIQUE KEY uq_quotations_id (id),
  KEY ix_quotations_number (number),
  KEY ix_quotations_customer (customer_id),
  KEY ix_quotations_status (status),
  KEY ix_quotations_created_by (created_by),
  KEY ix_quotations_follow_up (follow_up_date),
  KEY ix_quotations_date (quote_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS knz_orders (
  seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id VARCHAR(64) NOT NULL,
  number VARCHAR(190) NOT NULL,
  document_type VARCHAR(40) NOT NULL DEFAULT '',
  source_quote_id VARCHAR(64) NOT NULL DEFAULT '',
  customer_id VARCHAR(64) NOT NULL DEFAULT '',
  status VARCHAR(30) NOT NULL DEFAULT 'Draft',
  selection_hash CHAR(64) DEFAULT NULL,
  payload MEDIUMTEXT NOT NULL,
  created_by VARCHAR(64) DEFAULT NULL,
  updated_by VARCHAR(64) DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (seq),
  UNIQUE KEY uq_orders_id (id),
  UNIQUE KEY uq_orders_selection (selection_hash),
  KEY ix_orders_source (source_quote_id),
  KEY ix_orders_customer (customer_id),
  KEY ix_orders_created_by (created_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS knz_settings (
  name VARCHAR(64) NOT NULL,
  value TEXT,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS knz_login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip VARCHAR(45) NOT NULL,
  email VARCHAR(160) NOT NULL DEFAULT '',
  success TINYINT(1) NOT NULL DEFAULT 0,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_attempts_ip (ip, attempted_at),
  KEY ix_attempts_email (email, attempted_at),
  KEY ix_attempts_at (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS knz_activity_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id VARCHAR(64) NOT NULL DEFAULT '',
  action VARCHAR(40) NOT NULL,
  detail VARCHAR(255) NOT NULL DEFAULT '',
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_activity_user (user_id, created_at),
  KEY ix_activity_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
