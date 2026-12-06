-- =====================================================================
-- Service IT+ | IT Asset Inventory — Migration v4
-- Adds: employee assignment on network devices, plus the general IT
-- assets module (it_assets, asset_change_log) for non-scannable,
-- non-network-discoverable items imported via Excel/CSV.
--
-- Safe to run once against an existing serviceit_inventory database.
-- =====================================================================
USE serviceit_inventory;

ALTER TABLE discovered_devices
  ADD COLUMN employee_id INT UNSIGNED NULL AFTER linked_machine_id,
  ADD CONSTRAINT fk_device_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL;

CREATE TABLE it_assets (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asset_tag        VARCHAR(60)  NULL UNIQUE,
  serial_number    VARCHAR(120) NULL,
  asset_type       VARCHAR(80)  NULL,
  manufacturer     VARCHAR(120) NULL,
  model            VARCHAR(150) NULL,
  description      TEXT NULL,
  purchase_date    DATE NULL,
  warranty_expiry  DATE NULL,
  vendor           VARCHAR(150) NULL,
  cost             DECIMAL(12,2) NULL,
  location         VARCHAR(150) NULL,
  status           ENUM('active','spare','repair','retired','disposed') NOT NULL DEFAULT 'active',
  condition_rating VARCHAR(30) NULL,
  employee_id      INT UNSIGNED NULL,
  notes            TEXT NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_asset_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  INDEX (serial_number),
  INDEX (asset_type),
  INDEX (status)
) ENGINE=InnoDB;

CREATE TABLE asset_change_log (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asset_id      INT UNSIGNED NOT NULL,
  change_type   ENUM('added','removed','modified') NOT NULL,
  field_name    VARCHAR(150) NOT NULL,
  old_value     TEXT NULL,
  new_value     TEXT NULL,
  source        ENUM('manual','import') NOT NULL DEFAULT 'manual',
  changed_by    INT UNSIGNED NULL,
  changed_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_assetlog_asset FOREIGN KEY (asset_id) REFERENCES it_assets(id) ON DELETE CASCADE,
  CONSTRAINT fk_assetlog_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX (asset_id, changed_at)
) ENGINE=InnoDB;
