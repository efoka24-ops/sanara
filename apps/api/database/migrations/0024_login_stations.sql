ALTER TABLE users ADD COLUMN display_name VARCHAR(120);
CREATE TABLE login_stations (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  label VARCHAR(60) NOT NULL,
  created_by CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  last_used_at DATETIME(3),
  revoked_at DATETIME(3)
);
CREATE INDEX idx_login_stations_tenant ON login_stations (tenant_id)
