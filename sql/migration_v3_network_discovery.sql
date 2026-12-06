-- =====================================================================
-- Service IT+ | IT Asset Inventory — Migration v3
-- Adds network discovery (nmap-style subnet scan) support: network_scans,
-- discovered_devices, discovered_device_ports, network_change_log.
--
-- Safe to run once against an existing serviceit_inventory database.
-- =====================================================================
USE serviceit_inventory;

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
  linked_machine_id  INT UNSIGNED NULL,
  notes              TEXT NULL,
  last_scan_id       INT UNSIGNED NULL,
  first_seen_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_device_machine FOREIGN KEY (linked_machine_id) REFERENCES machines(id) ON DELETE SET NULL,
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
