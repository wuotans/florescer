-- Execute UMA vez apenas em banco existente da versão anterior. Faça backup antes.
CREATE TABLE IF NOT EXISTS clinics (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE patients
 ADD COLUMN role ENUM('patient','clinic') NOT NULL DEFAULT 'patient',
 ADD COLUMN clinic_id BIGINT UNSIGNED NULL,
 ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0,
 ADD INDEX idx_account_clinic(clinic_id,role),
 ADD CONSTRAINT fk_account_clinic FOREIGN KEY(clinic_id) REFERENCES clinics(id);
-- Contas antigas ficam sem vínculo. Não ficam acessíveis a nenhuma clínica.
