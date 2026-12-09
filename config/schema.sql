CREATE DATABASE IF NOT EXISTS omukambisi_isms
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE omukambisi_isms;

CREATE TABLE users (
  user_id       INT AUTO_INCREMENT PRIMARY KEY,
  full_name     VARCHAR(100) NOT NULL,
  username      VARCHAR(50)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('admin','storekeeper','sales') NOT NULL,
  status        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE categories (
  category_id   INT AUTO_INCREMENT PRIMARY KEY,
  category_name VARCHAR(60)  NOT NULL UNIQUE,
  description   VARCHAR(255) NULL
) ENGINE=InnoDB;

CREATE TABLE products (
  product_id        INT AUTO_INCREMENT PRIMARY KEY,
  category_id       INT NOT NULL,
  product_name      VARCHAR(120) NOT NULL,
  sku               VARCHAR(40)  NOT NULL UNIQUE,
  unit_of_measure   VARCHAR(20)  NOT NULL,
  unit_price        DECIMAL(12,2) NOT NULL DEFAULT 0 CHECK (unit_price >= 0),
  cost_price        DECIMAL(12,2) NOT NULL DEFAULT 0 CHECK (cost_price >= 0),  
  quantity_in_stock DECIMAL(12,2) NOT NULL DEFAULT 0 CHECK (quantity_in_stock >= 0),
  reorder_level     DECIMAL(12,2) NOT NULL DEFAULT 0,
  status            ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (category_id) REFERENCES categories(category_id)
) ENGINE=InnoDB;

CREATE TABLE customers (
  customer_id INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  phone       VARCHAR(20)  NULL,
  email       VARCHAR(100) NULL,
  address     VARCHAR(200) NULL,
  status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE suppliers (
  supplier_id    INT AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(120) NOT NULL,
  contact_person VARCHAR(100) NULL,
  phone          VARCHAR(20)  NULL,
  email          VARCHAR(100) NULL,
  address        VARCHAR(200) NULL,
  status         ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE purchases (
  purchase_id   INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id   INT NOT NULL,
  user_id       INT NOT NULL,       
  reference_no  VARCHAR(40) NULL,   
  purchase_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  total_amount  DECIMAL(14,2) NOT NULL DEFAULT 0,
  notes         VARCHAR(255) NULL,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id),
  FOREIGN KEY (user_id)     REFERENCES users(user_id),
  INDEX idx_purchase_date (purchase_date)
) ENGINE=InnoDB;

CREATE TABLE purchase_items (
  purchase_item_id INT AUTO_INCREMENT PRIMARY KEY,
  purchase_id      INT NOT NULL,
  product_id       INT NOT NULL,
  quantity         DECIMAL(12,2) NOT NULL CHECK (quantity > 0),
  unit_cost        DECIMAL(12,2) NOT NULL CHECK (unit_cost >= 0),
  subtotal         DECIMAL(14,2) NOT NULL,
  FOREIGN KEY (purchase_id) REFERENCES purchases(purchase_id) ON DELETE CASCADE,
  FOREIGN KEY (product_id)  REFERENCES products(product_id)
) ENGINE=InnoDB;

CREATE TABLE sales (
  sale_id        INT AUTO_INCREMENT PRIMARY KEY,
  invoice_no     VARCHAR(20) NOT NULL UNIQUE,   
  customer_id    INT NULL,                      
  user_id        INT NOT NULL,
  sale_date      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  subtotal       DECIMAL(14,2) NOT NULL DEFAULT 0,   
  vat_amount     DECIMAL(14,2) NOT NULL DEFAULT 0,   
  total_amount   DECIMAL(14,2) NOT NULL DEFAULT 0,   
  payment_status ENUM('paid','partial','unpaid') NOT NULL DEFAULT 'unpaid',
  status         ENUM('completed','cancelled') NOT NULL DEFAULT 'completed',
  notes          VARCHAR(255) NULL,
  FOREIGN KEY (customer_id) REFERENCES customers(customer_id),
  FOREIGN KEY (user_id)     REFERENCES users(user_id),
  INDEX idx_sale_date (sale_date)
) ENGINE=InnoDB;

CREATE TABLE sale_items (
  sale_item_id INT AUTO_INCREMENT PRIMARY KEY,
  sale_id      INT NOT NULL,
  product_id   INT NOT NULL,
  quantity     DECIMAL(12,2) NOT NULL CHECK (quantity > 0),
  unit_price   DECIMAL(12,2) NOT NULL CHECK (unit_price >= 0),
  subtotal     DECIMAL(14,2) NOT NULL,
  FOREIGN KEY (sale_id)    REFERENCES sales(sale_id) ON DELETE CASCADE,
  FOREIGN KEY (product_id) REFERENCES products(product_id)
) ENGINE=InnoDB;

CREATE TABLE payments (
  payment_id   INT AUTO_INCREMENT PRIMARY KEY,
  sale_id      INT NOT NULL,
  payment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  amount       DECIMAL(14,2) NOT NULL CHECK (amount > 0),
  method       ENUM('cash','mpesa','bank') NOT NULL DEFAULT 'cash',
  reference    VARCHAR(60) NULL,           
  received_by  INT NOT NULL,
  FOREIGN KEY (sale_id)     REFERENCES sales(sale_id),
  FOREIGN KEY (received_by) REFERENCES users(user_id)
) ENGINE=InnoDB;

CREATE TABLE stock_movements (
  movement_id    INT AUTO_INCREMENT PRIMARY KEY,
  product_id     INT NOT NULL,
  movement_type  ENUM('in','out','adjustment') NOT NULL,
  quantity       DECIMAL(12,2) NOT NULL,
  balance_after  DECIMAL(12,2) NOT NULL,
  reference_type ENUM('purchase','sale','adjustment') NOT NULL,
  reference_id   INT NOT NULL DEFAULT 0,
  user_id        INT NOT NULL,
  movement_date  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  notes          VARCHAR(255) NULL,
  FOREIGN KEY (product_id) REFERENCES products(product_id),
  FOREIGN KEY (user_id)    REFERENCES users(user_id),
  INDEX idx_movement_product (product_id, movement_date)
) ENGINE=InnoDB;

CREATE TABLE deliveries (
  delivery_id   INT AUTO_INCREMENT PRIMARY KEY,
  sale_id       INT NOT NULL,
  delivery_date DATE NOT NULL,
  driver_name   VARCHAR(100) NOT NULL,
  vehicle_reg   VARCHAR(20)  NOT NULL,
  destination   VARCHAR(200) NOT NULL,
  status        ENUM('pending','in_transit','delivered','cancelled') NOT NULL DEFAULT 'pending',
  notes         VARCHAR(255) NULL,
  recorded_by   INT NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (sale_id)     REFERENCES sales(sale_id),
  FOREIGN KEY (recorded_by) REFERENCES users(user_id)
) ENGINE=InnoDB;

CREATE TABLE fleet_drivers (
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

CREATE TABLE fleet_assets (
  asset_id          INT AUTO_INCREMENT PRIMARY KEY,
  asset_name        VARCHAR(120) NOT NULL,
  registration      VARCHAR(30) NULL UNIQUE,
  asset_type        ENUM('lorry','tipper','trailer','pickup','canter','caterpillar','other') NOT NULL,
  ownership         ENUM('company','hired') NOT NULL DEFAULT 'company',
  driver_id         INT NULL,
  driver_name       VARCHAR(100) NULL,
  status            ENUM('in_yard','out','maintenance','inactive') NOT NULL DEFAULT 'in_yard',
  current_location  VARCHAR(150) NOT NULL DEFAULT 'Company yard',
  created_by        INT NOT NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(user_id),
  FOREIGN KEY (driver_id) REFERENCES fleet_drivers(driver_id) ON DELETE SET NULL,
  INDEX idx_fleet_status (status),
  INDEX idx_fleet_type (asset_type),
  INDEX idx_fleet_asset_driver (driver_id)
) ENGINE=InnoDB;

CREATE TABLE fleet_movements (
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

CREATE TABLE fleet_costs (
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
