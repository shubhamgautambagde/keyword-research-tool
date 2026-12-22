-- Keyword Research Tool — MySQL 8 / InnoDB / utf8mb4 production schema.
-- Volume/CPC/competition are NULL until the user imports or enters them;
-- metric_source/metric_date record where every number came from.
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS settings (k VARCHAR(80) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','member') NOT NULL DEFAULT 'member',
  plan ENUM('free','pro','agency') NOT NULL DEFAULT 'free',
  is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS keyword_projects (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL, description TEXT, location VARCHAR(120) DEFAULT '',
  language VARCHAR(16) DEFAULT 'en', currency VARCHAR(8) DEFAULT 'INR',
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  INDEX idx_projects_user (user_id, status),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS seed_keywords (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, project_id BIGINT UNSIGNED NOT NULL,
  seed VARCHAR(190) NOT NULL, normalized VARCHAR(190) NOT NULL,
  location VARCHAR(120) DEFAULT '', language VARCHAR(16) DEFAULT 'en',
  created_at DATETIME NOT NULL, UNIQUE KEY uq_seed (project_id, normalized),
  FOREIGN KEY (project_id) REFERENCES keyword_projects(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS keyword_groups (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, project_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL, description TEXT, is_auto TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL, UNIQUE KEY uq_group (project_id, name),
  FOREIGN KEY (project_id) REFERENCES keyword_projects(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS keywords (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, project_id BIGINT UNSIGNED NOT NULL,
  seed_id BIGINT UNSIGNED NULL, group_id BIGINT UNSIGNED NULL,
  keyword VARCHAR(190) NOT NULL, normalized VARCHAR(190) NOT NULL,
  intent ENUM('informational','transactional','navigational','commercial') NOT NULL DEFAULT 'informational',
  source ENUM('generated','imported','manual') NOT NULL DEFAULT 'generated',
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  volume BIGINT UNSIGNED NULL, cpc DECIMAL(10,2) NULL, competition DECIMAL(4,3) NULL,
  serp_features VARCHAR(500) DEFAULT '', metric_source VARCHAR(190) DEFAULT '',
  metric_date DATE NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_kw (project_id, normalized),
  INDEX idx_kw_project (project_id, status), INDEX idx_kw_intent (project_id, intent),
  FOREIGN KEY (project_id) REFERENCES keyword_projects(id) ON DELETE CASCADE,
  FOREIGN KEY (seed_id) REFERENCES seed_keywords(id) ON DELETE SET NULL,
  FOREIGN KEY (group_id) REFERENCES keyword_groups(id) ON DELETE SET NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS keyword_metrics (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, keyword_id BIGINT UNSIGNED NOT NULL,
  volume BIGINT UNSIGNED NULL, cpc DECIMAL(10,2) NULL, competition DECIMAL(4,3) NULL,
  serp_features VARCHAR(500) DEFAULT '', source_label VARCHAR(190) DEFAULT '',
  source_date DATE NULL, created_at DATETIME NOT NULL,
  INDEX idx_metrics_kw (keyword_id, id),
  FOREIGN KEY (keyword_id) REFERENCES keywords(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS saved_lists (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NULL, name VARCHAR(160) NOT NULL, description TEXT,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  INDEX idx_lists_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (project_id) REFERENCES keyword_projects(id) ON DELETE SET NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS saved_keywords (
  list_id BIGINT UNSIGNED NOT NULL, keyword_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL, PRIMARY KEY (list_id, keyword_id),
  FOREIGN KEY (list_id) REFERENCES saved_lists(id) ON DELETE CASCADE,
  FOREIGN KEY (keyword_id) REFERENCES keywords(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS provider_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NULL,
  provider VARCHAR(80) NOT NULL, purpose VARCHAR(300) DEFAULT '',
  status VARCHAR(40) NOT NULL DEFAULT 'not_connected', detail VARCHAR(500) DEFAULT '',
  created_at DATETIME NOT NULL, INDEX idx_provider_status (status, created_at)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS contact_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL, message TEXT NOT NULL,
  status VARCHAR(40) NOT NULL DEFAULT 'stored_not_emailed', created_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, actor VARCHAR(190) DEFAULT '',
  action VARCHAR(80) NOT NULL, detail VARCHAR(500) DEFAULT '', created_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS rate_limits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, bucket VARCHAR(40) NOT NULL,
  ip_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL,
  INDEX idx_rate (bucket, ip_hash, created_at)) ENGINE=InnoDB;
