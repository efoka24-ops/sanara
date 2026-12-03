CREATE TABLE suppliers (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  name VARCHAR(160) NOT NULL,
  phone VARCHAR(32),
  email VARCHAR(190),
  address VARCHAR(255),
  payment_days INT NOT NULL,
  active TINYINT NOT NULL,
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_suppliers_tenant ON suppliers (tenant_id);
CREATE TABLE purchase_orders (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  number VARCHAR(30) NOT NULL,
  supplier_id CHAR(26) NOT NULL,
  status VARCHAR(16) NOT NULL,
  note VARCHAR(255),
  created_by CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  sent_at DATETIME(3),
  updated_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_po_tenant ON purchase_orders (tenant_id, status);
CREATE TABLE purchase_order_lines (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  order_id CHAR(26) NOT NULL,
  product_id CHAR(26) NOT NULL,
  qty_ordered INT NOT NULL,
  qty_received INT NOT NULL,
  unit_cost INT NOT NULL
);
CREATE INDEX idx_pol_order ON purchase_order_lines (order_id);
CREATE TABLE purchase_receipts (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  number VARCHAR(30) NOT NULL,
  order_id CHAR(26),
  supplier_id CHAR(26) NOT NULL,
  delivery_note VARCHAR(60),
  total INT NOT NULL,
  received_by CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_pr_tenant ON purchase_receipts (tenant_id, created_at);
CREATE TABLE purchase_receipt_lines (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  receipt_id CHAR(26) NOT NULL,
  order_line_id CHAR(26),
  product_id CHAR(26) NOT NULL,
  lot_number VARCHAR(60) NOT NULL,
  expiry DATE NOT NULL,
  qty INT NOT NULL,
  unit_cost INT NOT NULL,
  short_dated TINYINT NOT NULL
);
CREATE INDEX idx_prl_receipt ON purchase_receipt_lines (receipt_id);
CREATE TABLE supplier_invoices (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  supplier_id CHAR(26) NOT NULL,
  receipt_id CHAR(26),
  number VARCHAR(60) NOT NULL,
  invoice_date DATE NOT NULL,
  due_date DATE NOT NULL,
  total INT NOT NULL,
  gap INT NOT NULL,
  paid_at DATETIME(3),
  payment_ref VARCHAR(80),
  reminded_at DATETIME(3),
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_si_tenant ON supplier_invoices (tenant_id, due_date);
CREATE TABLE supplier_returns (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  number VARCHAR(30) NOT NULL,
  supplier_id CHAR(26) NOT NULL,
  product_id CHAR(26) NOT NULL,
  lot_id CHAR(26) NOT NULL,
  qty INT NOT NULL,
  unit_cost INT NOT NULL,
  reason VARCHAR(190) NOT NULL,
  credit_amount INT NOT NULL,
  credit_received_at DATETIME(3),
  created_by CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_sr_tenant ON supplier_returns (tenant_id);
ALTER TABLE products ADD COLUMN average_cost INT;
ALTER TABLE products ADD COLUMN default_supplier_id CHAR(26)
