CREATE TABLE IF NOT EXISTS parking_slots (
  id INT AUTO_INCREMENT PRIMARY KEY,
  slot_id INT NOT NULL UNIQUE,
  level_no TINYINT NOT NULL,
  row_label VARCHAR(2) NOT NULL,
  slot_number INT NOT NULL,
  zone VARCHAR(20) NOT NULL,
  price DECIMAL(10,2) NOT NULL,
  slot_type ENUM('Normal','EV','Premium') NOT NULL DEFAULT 'Normal',
  status ENUM('free','occupied','reserved') NOT NULL DEFAULT 'free',
  reserved_for_prime TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_level_status (level_no, status),
  INDEX idx_zone_status (zone, status)
);

DELETE FROM parking_slots;

INSERT INTO parking_slots (slot_id, level_no, row_label, slot_number, zone, price, slot_type, status, reserved_for_prime)
WITH RECURSIVE nums AS (
  SELECT 1 AS n
  UNION ALL
  SELECT n + 1 FROM nums WHERE n < 25
)
SELECT
  ((ASCII(r.row_label) - ASCII('A')) * 25) + nums.n AS slot_id,
  r.level_no,
  r.row_label,
  nums.n AS slot_number,
  r.zone,
  r.price,
  r.slot_type,
  CASE
    WHEN r.slot_type = 'Premium' AND nums.n IN (1, 2, 24, 25) THEN 'reserved'
    ELSE 'free'
  END AS status,
  CASE
    WHEN r.slot_type = 'Premium' AND nums.n IN (1, 2, 24, 25) THEN 1
    ELSE 0
  END AS reserved_for_prime
FROM nums
JOIN (
  SELECT 1 AS level_no, 'A' AS row_label, 'Zone A' AS zone, 20.00 AS price, 'Normal' AS slot_type UNION ALL
  SELECT 1, 'B', 'Zone A', 20.00, 'Normal' UNION ALL
  SELECT 1, 'C', 'Zone A', 20.00, 'Normal' UNION ALL
  SELECT 1, 'D', 'Zone A', 20.00, 'Normal' UNION ALL
  SELECT 1, 'E', 'Zone A', 20.00, 'Normal' UNION ALL
  SELECT 1, 'F', 'Zone A', 20.00, 'Normal' UNION ALL
  SELECT 1, 'G', 'Zone A', 20.00, 'Normal' UNION ALL
  SELECT 1, 'H', 'Zone A', 20.00, 'Normal' UNION ALL
  SELECT 2, 'I', 'Zone B', 15.00, 'Normal' UNION ALL
  SELECT 2, 'J', 'Zone B', 15.00, 'Normal' UNION ALL
  SELECT 2, 'K', 'Zone B', 15.00, 'Normal' UNION ALL
  SELECT 2, 'L', 'Zone B', 15.00, 'Normal' UNION ALL
  SELECT 2, 'M', 'Zone B', 15.00, 'Normal' UNION ALL
  SELECT 2, 'N', 'Zone B', 15.00, 'Normal' UNION ALL
  SELECT 3, 'O', 'Zone C', 30.00, 'EV' UNION ALL
  SELECT 3, 'P', 'Zone C', 30.00, 'EV' UNION ALL
  SELECT 3, 'Q', 'Zone C', 25.00, 'Premium' UNION ALL
  SELECT 3, 'R', 'Zone C', 25.00, 'Premium' UNION ALL
  SELECT 4, 'S', 'Rooftop', 25.00, 'Premium' UNION ALL
  SELECT 4, 'T', 'Rooftop', 25.00, 'Premium' UNION ALL
  SELECT 4, 'U', 'Rooftop', 25.00, 'Premium' UNION ALL
  SELECT 4, 'V', 'Rooftop', 25.00, 'Premium'
) AS r;
