CREATE TABLE stock_transfers (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  code VARCHAR(12) NOT NULL UNIQUE,
  product_name VARCHAR(190) NOT NULL,
  product_dci VARCHAR(190),
  product_id CHAR(26) NOT NULL,
  lot_id CHAR(26) NOT NULL,
  lot_number VARCHAR(60) NOT NULL,
  expiry DATE NOT NULL,
  unit_cost INT NOT NULL,
  qty INT NOT NULL,
  note VARCHAR(190),
  status VARCHAR(12) NOT NULL,
  sent_by CHAR(26) NOT NULL,
  sent_at DATETIME(3) NOT NULL,
  receiver_tenant_id CHAR(26),
  received_by CHAR(26),
  received_at DATETIME(3)
);
CREATE INDEX idx_transfers_tenant ON stock_transfers (tenant_id, status)
