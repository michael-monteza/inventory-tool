-- =====================================================================
-- Service IT+ | IT Asset Inventory System
-- Database schema (MySQL 5.7+ / 8.0+)
-- =====================================================================

CREATE DATABASE IF NOT EXISTS serviceit_inventory
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE serviceit_inventory;

-- ---------------------------------------------------------------------
-- Users of the WEB APPLICATION (IT staff, not employees/asset-holders)
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(60)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  full_name     VARCHAR(120) NOT NULL,
  email         VARCHAR(150) NULL,
  role          ENUM('admin','technician','viewer') NOT NULL DEFAULT 'technician',
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Employees (asset holders)
-- ---------------------------------------------------------------------
CREATE TABLE employees (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_number VARCHAR(40)  NULL UNIQUE,
  first_name    VARCHAR(80)  NOT NULL,
  last_name     VARCHAR(80)  NOT NULL,
  email         VARCHAR(150) NULL,
  department    VARCHAR(100) NULL,
  position      VARCHAR(100) NULL,
  site_location VARCHAR(100) NULL,
  status        ENUM('active','inactive','resigned') NOT NULL DEFAULT 'active',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (last_name, first_name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Machines (the core asset record)
-- Identity for matching a scan to a machine is machine_guid first,
-- falling back to serial_number, then hostname. This lets bulk-uploaded
-- files be renamed freely without breaking the match.
-- ---------------------------------------------------------------------
CREATE TABLE machines (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asset_tag         VARCHAR(60)  NULL UNIQUE,
  machine_guid      VARCHAR(80)  NULL UNIQUE,   -- Win32_ComputerSystemProduct.UUID
  hostname          VARCHAR(120) NOT NULL,
  serial_number     VARCHAR(120) NULL,
  machine_type      ENUM('laptop','desktop','server','other') NOT NULL DEFAULT 'laptop',
  manufacturer      VARCHAR(120) NULL,
  model             VARCHAR(150) NULL,
  bios_version      VARCHAR(100) NULL,
  os_name           VARCHAR(150) NULL,
  os_version        VARCHAR(60)  NULL,
  os_build          VARCHAR(60)  NULL,
  cpu               VARCHAR(200) NULL,
  cpu_cores         SMALLINT     NULL,
  ram_mb            INT UNSIGNED NULL,
  domain            VARCHAR(120) NULL,
  last_logged_user  VARCHAR(120) NULL,
  last_boot_time    DATETIME NULL,
  uptime_days       DECIMAL(6,2) NULL,
  pending_reboot    TINYINT(1) NULL,
  tpm_present       TINYINT(1) NULL,
  secure_boot_enabled TINYINT(1) NULL,
  employee_id       INT UNSIGNED NULL,
  status            ENUM('active','spare','repair','retired') NOT NULL DEFAULT 'active',
  notes             TEXT NULL,
  last_scan_at      DATETIME NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_machines_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  INDEX (hostname),
  INDEX (serial_number)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Raw scan uploads (one row per PowerShell JSON file received).
-- Kept for audit trail / re-processing; raw_json holds the full payload.
-- ---------------------------------------------------------------------
CREATE TABLE machine_scans (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id        INT UNSIGNED NULL,
  uploaded_filename VARCHAR(255) NOT NULL,
  match_method      ENUM('machine_guid','serial_number','hostname','new') NOT NULL,
  scan_taken_at     DATETIME NULL,
  raw_json          LONGTEXT NOT NULL,
  uploaded_by       INT UNSIGNED NULL,
  uploaded_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_scans_machine  FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE SET NULL,
  CONSTRAINT fk_scans_user     FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Installed software (current state). is_active=0 means the last scan
-- no longer reported it installed (kept for history instead of deleting).
-- ---------------------------------------------------------------------
CREATE TABLE machine_software (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id     INT UNSIGNED NOT NULL,
  name           VARCHAR(255) NOT NULL,
  version        VARCHAR(100) NULL,
  publisher      VARCHAR(150) NULL,
  install_date   DATE NULL,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  first_seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_software_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_machine_software (machine_id, name, version),
  INDEX (machine_id, is_active)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Installed OS patches / hotfixes (current state, same is_active pattern)
-- ---------------------------------------------------------------------
CREATE TABLE machine_patches (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id     INT UNSIGNED NOT NULL,
  hotfix_id      VARCHAR(30)  NOT NULL,   -- e.g. KB5031354
  description    VARCHAR(255) NULL,
  installed_on   DATE NULL,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  first_seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_patches_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_machine_hotfix (machine_id, hotfix_id),
  INDEX (machine_id, is_active)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Disks (current snapshot, replaced each scan)
-- ---------------------------------------------------------------------
CREATE TABLE machine_disks (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id    INT UNSIGNED NOT NULL,
  drive_letter  VARCHAR(10)  NULL,
  label         VARCHAR(100) NULL,
  total_gb      DECIMAL(10,2) NULL,
  free_gb       DECIMAL(10,2) NULL,
  media_type    VARCHAR(30) NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_disks_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Network adapters (current snapshot, replaced each scan)
-- ---------------------------------------------------------------------
CREATE TABLE machine_network (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id     INT UNSIGNED NOT NULL,
  adapter_name   VARCHAR(150) NULL,
  mac_address    VARCHAR(30) NULL,
  ip_address     VARCHAR(45) NULL,
  gateway        VARCHAR(45) NULL,
  dns_servers    VARCHAR(255) NULL,
  dhcp_enabled   TINYINT(1) NULL,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_network_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Display adapters / monitors (current snapshot, replaced each scan).
-- This is the richest data DxDiag.txt uploads actually contain, so it's
-- kept as its own table rather than folded into machines directly —
-- a machine can report more than one adapter/monitor combination.
-- ---------------------------------------------------------------------
CREATE TABLE machine_displays (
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

-- ---------------------------------------------------------------------
-- Battery health (single current row per machine — absent for desktops).
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- Antivirus products reported via SecurityCenter2 (snapshot, replaced each scan)
-- ---------------------------------------------------------------------
CREATE TABLE machine_antivirus (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id  INT UNSIGNED NOT NULL,
  name        VARCHAR(150) NULL,
  state_code  VARCHAR(20) NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_av_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- BitLocker volume status (snapshot, replaced each scan)
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- Windows Firewall profile status (snapshot, replaced each scan)
-- ---------------------------------------------------------------------
CREATE TABLE machine_firewall_profiles (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id  INT UNSIGNED NOT NULL,
  profile     VARCHAR(30) NULL,
  enabled     TINYINT(1) NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_firewall_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  INDEX (machine_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Listening TCP ports (snapshot, replaced each scan — not diffed, too
-- routine to be worth a change_log entry every time one process restarts).
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- Windows services (snapshot, replaced each scan — same rationale as ports)
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- Local Administrators group membership — DIFFED (is_active pattern) since
-- an added/removed local admin is a security-relevant event worth logging.
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- Physical disks — DIFFED (is_active pattern) so a health_status change
-- (e.g. Healthy -> Warning) shows up in the change history.
-- ---------------------------------------------------------------------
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

-- ---------------------------------------------------------------------
-- Change log: the audit trail driving "record changes for tracking".
-- One row per detected difference (system field, software add/remove,
-- patch add/remove, employee (re)assignment, status change, etc.)
-- ---------------------------------------------------------------------
CREATE TABLE change_log (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  machine_id    INT UNSIGNED NOT NULL,
  scan_id       INT UNSIGNED NULL,
  category      ENUM('system','software','patch','hardware','network','assignment','status','security','other') NOT NULL,
  change_type   ENUM('added','removed','modified') NOT NULL,
  field_name    VARCHAR(150) NOT NULL,
  old_value     TEXT NULL,
  new_value     TEXT NULL,
  changed_by    INT UNSIGNED NULL,        -- NULL = automatic (from a scan)
  changed_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_changelog_machine FOREIGN KEY (machine_id) REFERENCES machines(id) ON DELETE CASCADE,
  CONSTRAINT fk_changelog_scan    FOREIGN KEY (scan_id) REFERENCES machine_scans(id) ON DELETE SET NULL,
  CONSTRAINT fk_changelog_user    FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX (machine_id, changed_at)
) ENGINE=InnoDB;

-- NOTE: the default admin user is created by running install.php once
-- after importing this schema — it generates a proper PHP password_hash().

-- ---------------------------------------------------------------------
-- Network discovery (nmap-style subnet scans) — a different shape than a
-- machine's own self-report: one scan run reports many OTHER devices,
-- identified only by IP/MAC, often with no hostname or agent installed.
-- ---------------------------------------------------------------------
CREATE TABLE network_scans (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scanner_host       VARCHAR(150) NULL,
  target_subnets     TEXT NULL,
  total_hosts_found  INT UNSIGNED NULL,
  scan_time          DATETIME NULL,
  raw_json           LONGTEXT NOT NULL,
  uploaded_by        INT UNSIGNED NULL,
  uploaded_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_netscan_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Persistent record of a device seen on the network. Matched by MAC address
-- when it's a real MAC; falls back to IP address when the scanner couldn't
-- resolve one (e.g. "N/A (Local Host)" — which recurs across several
-- different IPs in the same scan, so it can never be a matching key itself).
CREATE TABLE discovered_devices (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mac_address        VARCHAR(30) NULL,
  ip_address         VARCHAR(45) NOT NULL,
  vendor             VARCHAR(150) NULL,
  hostname           VARCHAR(150) NULL,
  device_type        VARCHAR(60) NULL,
  status             VARCHAR(20) NULL,
  triage_status      ENUM('new','reviewed','ignored') NOT NULL DEFAULT 'new',
  linked_machine_id  INT UNSIGNED NULL,
  employee_id        INT UNSIGNED NULL,
  notes              TEXT NULL,
  last_scan_id       INT UNSIGNED NULL,
  first_seen_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_device_machine FOREIGN KEY (linked_machine_id) REFERENCES machines(id) ON DELETE SET NULL,
  CONSTRAINT fk_device_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_device_scan FOREIGN KEY (last_scan_id) REFERENCES network_scans(id) ON DELETE SET NULL,
  INDEX (mac_address),
  INDEX (ip_address)
) ENGINE=InnoDB;

-- Open ports per device — DIFFED (is_active pattern): a newly opened port
-- on a network device is a meaningful security event, same reasoning as
-- physical disk health and local admins for machines.
CREATE TABLE discovered_device_ports (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id      INT UNSIGNED NOT NULL,
  port           INT UNSIGNED NOT NULL,
  protocol       VARCHAR(10) NULL,
  service        VARCHAR(60) NULL,
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  first_seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ports_device FOREIGN KEY (device_id) REFERENCES discovered_devices(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_device_port (device_id, port, protocol),
  INDEX (device_id, is_active)
) ENGINE=InnoDB;

-- A separate audit trail from change_log, since that table's machine_id is
-- NOT NULL and FKs to `machines` — network devices aren't machines.
CREATE TABLE network_change_log (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id     INT UNSIGNED NOT NULL,
  scan_id       INT UNSIGNED NULL,
  category      ENUM('discovery','port','status','other') NOT NULL,
  change_type   ENUM('added','removed','modified') NOT NULL,
  field_name    VARCHAR(150) NOT NULL,
  old_value     TEXT NULL,
  new_value     TEXT NULL,
  changed_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_netchangelog_device FOREIGN KEY (device_id) REFERENCES discovered_devices(id) ON DELETE CASCADE,
  CONSTRAINT fk_netchangelog_scan FOREIGN KEY (scan_id) REFERENCES network_scans(id) ON DELETE SET NULL,
  INDEX (device_id, changed_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- General IT assets: anything that isn't a scannable PC and isn't
-- discoverable on the network either (monitors, UPS units, printers
-- bought before your network-discovery process existed, software
-- licenses, peripherals, furniture, etc.). Populated by manual entry or
-- bulk Excel/CSV import — see api/asset_import_handler.php.
-- ---------------------------------------------------------------------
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

-- Audit trail for it_assets, same is_active-free pattern as change_log but
-- scoped to this table since it FKs to it_assets rather than machines.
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

-- ---------------------------------------------------------------------
-- Asset lifecycle documents: allocation, transfer, return, turnover
-- (offboarding or single-asset), pull-out permits, and disposal/
-- retirement. Each event generates a branded, downloadable PDF (see
-- includes/pdf_writer.php, includes/lifecycle_pdf.php) and updates the
-- covered asset's lifecycle_status — a separate concept from the
-- operational `status` column already on machines/it_assets (which
-- drives dashboards and inventory filtering). lifecycle_status instead
-- tracks *document-driven* custody state using the vocabulary these
-- forms use: IN_STOCK, ASSIGNED, TRANSFERRED, RETURNED,
-- PULLOUT_APPROVED, DISPOSED, RETIRED.
-- ---------------------------------------------------------------------
ALTER TABLE machines
  ADD COLUMN lifecycle_status ENUM('IN_STOCK','ASSIGNED','TRANSFERRED','RETURNED','PULLOUT_APPROVED','DISPOSED','RETIRED') NOT NULL DEFAULT 'IN_STOCK';
ALTER TABLE it_assets
  ADD COLUMN lifecycle_status ENUM('IN_STOCK','ASSIGNED','TRANSFERRED','RETURNED','PULLOUT_APPROVED','DISPOSED','RETIRED') NOT NULL DEFAULT 'IN_STOCK';

CREATE TABLE asset_lifecycle_events (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_number     VARCHAR(40) NOT NULL UNIQUE,
  event_type          ENUM('allocation','transfer','return','turnover_offboarding','turnover_single','pullout','disposal') NOT NULL,
  asset_scope         ENUM('machine','it_asset') NULL, -- NULL for turnover_offboarding (many assets — see asset_lifecycle_event_items)
  asset_id            INT UNSIGNED NULL,
  from_employee_id    INT UNSIGNED NULL,
  to_employee_id      INT UNSIGNED NULL,
  from_location       VARCHAR(150) NULL,
  to_location         VARCHAR(150) NULL,
  event_date          DATE NOT NULL,
  condition_rating    VARCHAR(30) NULL,
  accessories         TEXT NULL,
  notes               TEXT NULL,
  pullout_valid_from  DATE NULL,
  pullout_valid_to    DATE NULL,
  disposal_reason     VARCHAR(150) NULL,
  salvage_value       DECIMAL(12,2) NULL,
  releasing_officer   VARCHAR(150) NULL,
  approving_officer   VARCHAR(150) NULL,
  security_officer    VARCHAR(150) NULL,
  pdf_path            VARCHAR(255) NULL,
  created_by          INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_lifecycle_from_emp FOREIGN KEY (from_employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_lifecycle_to_emp   FOREIGN KEY (to_employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_lifecycle_user     FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX (asset_scope, asset_id),
  INDEX (event_type)
) ENGINE=InnoDB;

-- Line items for turnover_offboarding, which covers every active asset
-- assigned to one employee under a single document rather than one asset.
CREATE TABLE asset_lifecycle_event_items (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id       INT UNSIGNED NOT NULL,
  asset_scope    ENUM('machine','it_asset') NOT NULL,
  asset_id       INT UNSIGNED NOT NULL,
  item_condition VARCHAR(30) NULL,
  item_notes     VARCHAR(255) NULL,
  CONSTRAINT fk_eventitem_event FOREIGN KEY (event_id) REFERENCES asset_lifecycle_events(id) ON DELETE CASCADE,
  INDEX (event_id)
) ENGINE=InnoDB;
