-- Safe, additive migration for the Fleet & Costs module.
-- Run this against the existing omukambisi_isms database. It does not drop or
-- change any existing tables or records.
USE omukambisi_isms;

CREATE TABLE IF NOT EXISTS fleet_assets (
  asset_id          INT AUTO_INCREMENT PRIMARY KEY,
  asset_name        VARCHAR(120) NOT NULL,
  registration      VARCHAR(30) NULL UNIQUE,
  asset_type        ENUM('lorry','tipper','trailer','pickup','canter','caterpillar','other') NOT NULL,
  ownership         ENUM('company','hired') NOT NULL DEFAULT 'company',
  driver_name       VARCHAR(100) NULL,
  status            ENUM('in_yard','out','maintenance','inactive') NOT NULL DEFAULT 'in_yard',
  current_location  VARCHAR(150) NOT NULL DEFAULT 'Company yard',
  created_by        INT NOT NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(user_id),
  INDEX idx_fleet_status (status),
  INDEX idx_fleet_type (asset_type)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fleet_movements (
  movement_id   INT AUTO_INCREMENT PRIMARY KEY,
  asset_id      INT NOT NULL,
  direction     ENUM('out','in') NOT NULL,
  location      VARCHAR(150) NOT NULL,
  movement_at   DATETIME NOT NULL,
  purpose       VARCHAR(150) NULL,
  notes         VARCHAR(255) NULL,
  recorded_by   INT NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (asset_id) REFERENCES fleet_assets(asset_id) ON DELETE RESTRICT,
  FOREIGN KEY (recorded_by) REFERENCES users(user_id),
  INDEX idx_fleet_movement_asset_time (asset_id, movement_at),
  INDEX idx_fleet_movement_time (movement_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fleet_costs (
  cost_id        INT AUTO_INCREMENT PRIMARY KEY,
  asset_id       INT NULL,
  cost_type      ENUM('fuel','maintenance','other','caterpillar_hire') NOT NULL,
  description    VARCHAR(160) NOT NULL,
  cost_date      DATE NOT NULL,
  litres         DECIMAL(10,2) NULL,
  hours          DECIMAL(10,2) NULL,
  rate_per_hour  DECIMAL(12,2) NULL,
  amount         DECIMAL(14,2) NOT NULL,
  details        VARCHAR(255) NULL,
  recorded_by    INT NOT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (asset_id) REFERENCES fleet_assets(asset_id) ON DELETE RESTRICT,
  FOREIGN KEY (recorded_by) REFERENCES users(user_id),
  INDEX idx_fleet_cost_date (cost_date),
  INDEX idx_fleet_cost_type_date (cost_type, cost_date),
  INDEX idx_fleet_cost_asset_date (asset_id, cost_date)
) ENGINE=InnoDB;
