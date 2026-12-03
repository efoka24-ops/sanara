CREATE TABLE trusted_devices (
  id CHAR(26) NOT NULL PRIMARY KEY,
  user_id CHAR(26) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  label VARCHAR(60) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  last_used_at DATETIME(3),
  expires_at DATETIME(3) NOT NULL,
  revoked_at DATETIME(3)
);
CREATE INDEX idx_trusted_devices_user ON trusted_devices (user_id);
ALTER TABLE users ADD COLUMN mfa_sms TINYINT NOT NULL DEFAULT 0
