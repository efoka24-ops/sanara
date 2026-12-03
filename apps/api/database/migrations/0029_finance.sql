CREATE TABLE expenses (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  spent_on DATE NOT NULL,
  category VARCHAR(30) NOT NULL,
  label VARCHAR(190) NOT NULL,
  amount INT NOT NULL,
  vat_amount INT NOT NULL,
  method VARCHAR(16) NOT NULL,
  reference VARCHAR(80),
  created_by CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  cancelled_at DATETIME(3)
);
CREATE INDEX idx_expenses_tenant ON expenses (tenant_id, spent_on);
CREATE TABLE period_locks (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  period VARCHAR(7) NOT NULL,
  locked_by CHAR(26) NOT NULL,
  locked_at DATETIME(3) NOT NULL,
  UNIQUE (tenant_id, period)
)
