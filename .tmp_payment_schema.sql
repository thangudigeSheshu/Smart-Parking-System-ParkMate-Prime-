ALTER TABLE parking_slots
  ADD COLUMN IF NOT EXISTS held_by_payment_id INT NULL,
  ADD COLUMN IF NOT EXISTS hold_expires_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS payment_transactions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  slot_id INT NOT NULL,
  ticket_id INT NULL,
  provider VARCHAR(20) NOT NULL,
  provider_order_id VARCHAR(120) NULL,
  provider_payment_id VARCHAR(120) NULL,
  provider_signature VARCHAR(255) NULL,
  provider_refund_id VARCHAR(120) NULL,
  amount DECIMAL(10,2) NOT NULL,
  refunded_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
  currency VARCHAR(10) NOT NULL DEFAULT 'INR',
  vehicle_number VARCHAR(30) NULL,
  vehicle_type VARCHAR(20) NULL,
  duration_hours INT NOT NULL DEFAULT 1,
  status ENUM('created','paid','failed','expired','refunded') NOT NULL DEFAULT 'created',
  notes TEXT NULL,
  expires_at DATETIME NULL,
  verified_at DATETIME NULL,
  refunded_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_pay_user (user_id, created_at),
  INDEX idx_pay_slot (slot_id, status),
  INDEX idx_pay_order (provider_order_id),
  INDEX idx_pay_payment (provider_payment_id)
);
