CREATE TABLE autonomy_rules (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL UNIQUE,
  min_confidence SMALLINT NOT NULL,
  sampling_percent SMALLINT NOT NULL,
  alert_below SMALLINT NOT NULL,
  updated_by CHAR(26),
  updated_at DATETIME(3) NOT NULL
);
CREATE TABLE autonomy_changes (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  from_level SMALLINT NOT NULL,
  to_level SMALLINT NOT NULL,
  reason VARCHAR(190),
  user_id CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_autonomy_changes ON autonomy_changes (tenant_id, created_at);
ALTER TABLE quotes ADD COLUMN auto_level SMALLINT;
ALTER TABLE quotes ADD COLUMN sample_status VARCHAR(12);
ALTER TABLE quotes ADD COLUMN sample_checked_by CHAR(26);
ALTER TABLE quotes ADD COLUMN sample_checked_at DATETIME(3)
