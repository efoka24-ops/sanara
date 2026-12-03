CREATE TABLE patients (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NOT NULL,
  birth_date DATE,
  sex VARCHAR(1),
  phone VARCHAR(32),
  allergies TEXT,
  history TEXT,
  chronic TEXT,
  consent TINYINT NOT NULL,
  anonymized_at DATETIME(3),
  created_at DATETIME(3) NOT NULL,
  updated_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_patients_tenant ON patients (tenant_id, last_name);
CREATE TABLE prescriptions (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  patient_id CHAR(26) NOT NULL,
  number VARCHAR(30) NOT NULL,
  prescriber VARCHAR(120) NOT NULL,
  prescriber_number VARCHAR(40),
  issued_on DATE NOT NULL,
  renewals INT NOT NULL,
  scan_storage_id VARCHAR(64),
  scan_mime VARCHAR(60),
  status VARCHAR(12) NOT NULL,
  created_by CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_prescriptions_patient ON prescriptions (tenant_id, patient_id);
CREATE TABLE prescription_lines (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  prescription_id CHAR(26) NOT NULL,
  product_id CHAR(26),
  label VARCHAR(190) NOT NULL,
  posology VARCHAR(190),
  qty_prescribed INT NOT NULL,
  qty_dispensed INT NOT NULL
);
CREATE INDEX idx_pl_prescription ON prescription_lines (prescription_id);
CREATE TABLE controlled_register (
  id CHAR(26) NOT NULL PRIMARY KEY,
  tenant_id CHAR(26) NOT NULL,
  number VARCHAR(30) NOT NULL,
  product_id CHAR(26) NOT NULL,
  product_name VARCHAR(190) NOT NULL,
  lot_number VARCHAR(60),
  qty INT NOT NULL,
  patient_id CHAR(26),
  patient_name VARCHAR(160) NOT NULL,
  prescriber VARCHAR(120) NOT NULL,
  prescription_ref VARCHAR(60) NOT NULL,
  pharmacist_id CHAR(26) NOT NULL,
  sale_id CHAR(26) NOT NULL,
  created_at DATETIME(3) NOT NULL
);
CREATE INDEX idx_register_tenant ON controlled_register (tenant_id, created_at);
ALTER TABLE sales ADD COLUMN patient_id CHAR(26);
ALTER TABLE sales ADD COLUMN prescription_id CHAR(26);
ALTER TABLE sale_lines ADD COLUMN prescription_line_id CHAR(26)
