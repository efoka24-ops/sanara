CREATE TABLE otp_challenges (
  id CHAR(26) NOT NULL PRIMARY KEY,
  code_hash CHAR(64) NOT NULL,
  attempts INT NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  used_at DATETIME(3),
  created_at DATETIME(3) NOT NULL
);
ALTER TABLE activation_tokens ADD COLUMN pending_hash VARCHAR(255);
ALTER TABLE activation_tokens ADD COLUMN otp_id VARCHAR(64)
