-- Run once for an existing Omukambisi database.
-- Delivered means goods reached the customer; returned means the vehicle is back at the yard.
ALTER TABLE deliveries
  MODIFY status ENUM('pending','in_transit','delivered','returned','cancelled') NOT NULL DEFAULT 'pending';
