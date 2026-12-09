-- Final deliverable links pushed from automation (n8n) per task_code.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS whatsapp_final_links (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  task_code VARCHAR(32) NOT NULL,
  file_name VARCHAR(255) NULL DEFAULT NULL,
  final_link VARCHAR(2000) NULL DEFAULT NULL,
  drive_file_id VARCHAR(128) NULL DEFAULT NULL,
  folder_id VARCHAR(128) NULL DEFAULT NULL,
  billing_id BIGINT UNSIGNED NULL DEFAULT NULL,
  invoice_number VARCHAR(64) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_wa_final_task (task_code),
  KEY ix_wa_final_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
