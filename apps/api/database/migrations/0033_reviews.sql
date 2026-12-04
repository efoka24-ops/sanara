CREATE TABLE pharmacy_reviews (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  request_id CHAR(26) NOT NULL UNIQUE,
  first_name VARCHAR(80) NOT NULL,
  rating TINYINT NOT NULL,
  comment VARCHAR(500),
  status VARCHAR(12) NOT NULL,
  moderated_by CHAR(26),
  moderated_at DATETIME(3),
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_reviews_tenant ON pharmacy_reviews (tenant_id, status)
