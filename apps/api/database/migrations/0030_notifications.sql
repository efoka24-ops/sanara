CREATE TABLE notification_prefs (
  id CHAR(26) NOT NULL PRIMARY KEY,
  user_id CHAR(26) NOT NULL,
  event VARCHAR(30) NOT NULL,
  channel VARCHAR(10) NOT NULL,
  enabled TINYINT NOT NULL,
  UNIQUE (user_id, event, channel)
);
CREATE TABLE user_notifications (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  user_id CHAR(26) NOT NULL,
  kind VARCHAR(30) NOT NULL,
  title VARCHAR(190) NOT NULL,
  body VARCHAR(500),
  link VARCHAR(190),
  created_at DATETIME(3) NOT NULL,
  read_at DATETIME(3)
);
CREATE INDEX idx_notifications_user ON user_notifications (tenant_id, user_id, read_at);
CREATE TABLE consent_log (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  subject_type VARCHAR(20) NOT NULL,
  subject_id CHAR(26) NOT NULL,
  purpose VARCHAR(40) NOT NULL,
  granted TINYINT NOT NULL,
  actor_id CHAR(26),
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_consent_subject ON consent_log (tenant_id, subject_type, subject_id);
ALTER TABLE request_documents ADD COLUMN purged_at DATETIME(3)
