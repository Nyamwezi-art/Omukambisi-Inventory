-- Apply once after fleet_migration.sql on an existing project database.
-- This adds driver profiles and links them to fleet assets without removing
-- the existing driver_name values or any other records.
USE omukambisi_isms;

CREATE TABLE IF NOT EXISTS fleet_drivers (
  driver_id                INT AUTO_INCREMENT PRIMARY KEY,
  full_name                VARCHAR(120) NOT NULL,
  phone                    VARCHAR(30) NOT NULL,
  national_id              VARCHAR(30) NULL,
  license_number           VARCHAR(50) NOT NULL UNIQUE,
  license_class            VARCHAR(60) NULL,
  license_expiry           DATE NULL,
  emergency_contact_name   VARCHAR(120) NULL,
  emergency_contact_phone  VARCHAR(30) NULL,
  address                  VARCHAR(180) NULL,
  status                   ENUM('active','inactive') NOT NULL DEFAULT 'active',
  notes                    VARCHAR(255) NULL,
  created_by               INT NOT NULL,
  created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(user_id),
  INDEX idx_fleet_driver_status (status),
  INDEX idx_fleet_driver_name (full_name)
) ENGINE=InnoDB;

ALTER TABLE fleet_assets
  ADD COLUMN driver_id INT NULL AFTER ownership,
  ADD INDEX idx_fleet_asset_driver (driver_id),
  ADD CONSTRAINT fk_fleet_asset_driver
    FOREIGN KEY (driver_id) REFERENCES fleet_drivers(driver_id) ON DELETE SET NULL;
