-- Run once for an existing Omukambisi database.
CREATE TABLE market_price_checks (
  check_id     INT AUTO_INCREMENT PRIMARY KEY,
  organization VARCHAR(120) NOT NULL,
  product_id   INT NOT NULL,
  checked_on   DATE NOT NULL,
  unit_price   DECIMAL(12,2) NOT NULL,
  notes        VARCHAR(255) NULL,
  recorded_by  INT NOT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE RESTRICT,
  FOREIGN KEY (recorded_by) REFERENCES users(user_id),
  INDEX idx_market_product_date (product_id, checked_on),
  INDEX idx_market_organization_date (organization, checked_on)
) ENGINE=InnoDB;
