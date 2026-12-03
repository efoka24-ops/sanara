ALTER TABLE customers ADD COLUMN loyalty_points INT NOT NULL DEFAULT 0;
ALTER TABLE customers ADD COLUMN last_reminded_at DATETIME(3)
