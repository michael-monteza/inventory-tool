-- =====================================================================
-- Service IT+ | IT Asset Inventory — Migration v2
-- Adds: security stance (AV/BitLocker/firewall/TPM/Secure Boot),
-- listening ports, running services, battery health, physical disk
-- health, local admins, uptime/pending-reboot, and richer network info.
--
-- Safe to run once against an existing serviceit_inventory database
-- that was created from an earlier version of sql/schema.sql.
--
-- If a statement errors with "Duplicate column name" or "Table already
-- exists", that one piece was already applied — skip it and run the rest.
-- =====================================================================
USE serviceit_inventory;

-- ---- New scalar fields on machines ----
ALTER TABLE machines
  ADD COLUMN last_boot_time DATETIME NULL AFTER last_logged_user,
  ADD COLUMN uptime_days DECIMAL(6,2) NULL AFTER last_boot_time,
  ADD COLUMN pending_reboot TINYINT(1) NULL AFTER uptime_days,
  ADD COLUMN tpm_present TINYINT(1) NULL AFTER pending_reboot,
  ADD COLUMN secure_boot_enabled TINYINT(1) NULL AFTER tpm_present;

-- ---- Richer network info ----
ALTER TABLE machine_network
  ADD COLUMN gateway VARCHAR(45) NULL AFTER ip_address,
  ADD COLUMN dns_servers VARCHAR(255) NULL AFTER gateway;

-- ---- Allow the 'security' category in the audit trail ----
ALTER TABLE change_log
  MODIFY COLUMN category ENUM('system','software','patch','hardware','network','assignment','status','security','other') NOT NULL;

-- ---- machine_displays (skip if you already ran the earlier DxDiag patch) ----
CREATE TABLE IF NOT EXISTS machine_displays (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id     INT UNSIGNED NOT NULL,
  adapter_name   VARCHAR(150) NULL,
  manufacturer   VARCHAR(150) NULL,
  driver_version VARCHAR(60)  NULL,
  memory_mb      INT UNSIGNED NULL,
  monitor_name   VARCHAR(150) NULL,
  monitor_model  VARCHAR(100) NULL,
  current_mode   VARCHAR(100) NULL,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_displays_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---- Battery ----
CREATE TABLE machine_battery (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id          INT UNSIGNED NOT NULL,
  status              VARCHAR(40) NULL,
  charge_percent      TINYINT UNSIGNED NULL,
  health_pct          DECIMAL(5,2) NULL,
  design_capacity_mwh INT UNSIGNED NULL,
  full_capacity_mwh   INT UNSIGNED NULL,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_battery_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_battery_machine (machine_id)
) ENGINE=InnoDB;

-- ---- Antivirus ----
CREATE TABLE machine_antivirus (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id  INT UNSIGNED NOT NULL,
  name        VARCHAR(150) NULL,
  state_code  VARCHAR(20) NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_av_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---- BitLocker ----
CREATE TABLE machine_bitlocker (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id          INT UNSIGNED NOT NULL,
  mount_point         VARCHAR(10) NULL,
  protection_status   VARCHAR(30) NULL,
  encryption_percent  DECIMAL(5,2) NULL,
  volume_type         VARCHAR(30) NULL,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_bitlocker_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---- Firewall profiles ----
CREATE TABLE machine_firewall_profiles (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id  INT UNSIGNED NOT NULL,
  profile     VARCHAR(30) NULL,
  enabled     TINYINT(1) NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_firewall_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---- Listening ports ----
CREATE TABLE machine_listening_ports (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id    INT UNSIGNED NOT NULL,
  protocol      VARCHAR(10) NULL,
  local_address VARCHAR(45) NULL,
  local_port    INT UNSIGNED NULL,
  process_id    INT UNSIGNED NULL,
  process_name  VARCHAR(150) NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ports_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---- Services ----
CREATE TABLE machine_services (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id    INT UNSIGNED NOT NULL,
  name          VARCHAR(150) NULL,
  display_name  VARCHAR(255) NULL,
  state         VARCHAR(30) NULL,
  start_mode    VARCHAR(30) NULL,
  account       VARCHAR(150) NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_services_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---- Local Administrators (diffed) ----
CREATE TABLE machine_local_admins (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id     INT UNSIGNED NOT NULL,
  name           VARCHAR(150) NOT NULL,
  object_type    VARCHAR(30) NULL,
  principal      VARCHAR(30) NULL,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  first_seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_admins_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_machine_admin (machine_id, name),
  INDEX (machine_id, is_active)
) ENGINE=InnoDB;

-- ---- Physical disks (diffed) ----
CREATE TABLE machine_physical_disks (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id     INT UNSIGNED NOT NULL,
  friendly_name  VARCHAR(150) NOT NULL,
  media_type     VARCHAR(30) NULL,
  bus_type       VARCHAR(30) NULL,
  size_gb        DECIMAL(10,2) NULL,
  health_status  VARCHAR(30) NULL,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  first_seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_physdisks_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_machine_physdisk (machine_id, friendly_name, bus_type),
  INDEX (machine_id, is_active)
) ENGINE=InnoDB;
