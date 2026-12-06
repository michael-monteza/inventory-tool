-- =====================================================================
-- Service IT+ | IT Asset Inventory — Full Test Data Reset
--
-- WARNING: this permanently deletes ALL machines, scans, change history,
-- and employees. Everything below the line runs by default.
--
-- User accounts (the `users` table — your login) are handled separately,
-- further down, and are OFF by default so you don't lock yourself out
-- mid-test. Read the note before that section if you want to wipe those too.
--
-- Usage:
--   mysql -u root -p serviceit_inventory < sql/reset_test_data.sql
-- or paste into phpMyAdmin's SQL tab with serviceit_inventory selected.
-- =====================================================================
USE serviceit_inventory;

SET FOREIGN_KEY_CHECKS = 0;

-- ---- Audit trail & scan history ----
TRUNCATE TABLE change_log;
TRUNCATE TABLE machine_scans;

-- ---- Per-machine data ----
TRUNCATE TABLE machine_software;
TRUNCATE TABLE machine_patches;
TRUNCATE TABLE machine_disks;
TRUNCATE TABLE machine_displays;
TRUNCATE TABLE machine_battery;
TRUNCATE TABLE machine_antivirus;
TRUNCATE TABLE machine_bitlocker;
TRUNCATE TABLE machine_firewall_profiles;
TRUNCATE TABLE machine_listening_ports;
TRUNCATE TABLE machine_services;
TRUNCATE TABLE machine_local_admins;
TRUNCATE TABLE machine_physical_disks;
TRUNCATE TABLE machine_network;

-- ---- Network discovery data ----
TRUNCATE TABLE network_change_log;
TRUNCATE TABLE discovered_device_ports;
TRUNCATE TABLE discovered_devices;
TRUNCATE TABLE network_scans;

-- ---- Machines & employees ----
TRUNCATE TABLE machines;

-- ---- Lifecycle documents ----
TRUNCATE TABLE asset_lifecycle_event_items;
TRUNCATE TABLE asset_lifecycle_events;

TRUNCATE TABLE asset_change_log;
TRUNCATE TABLE it_assets;
TRUNCATE TABLE employees;

SET FOREIGN_KEY_CHECKS = 1;

SELECT 'Reset complete: machines, scans, change history, and employees are now empty.' AS status;

-- =====================================================================
-- OPTIONAL — wipe user accounts (your logins) too.
--
-- Only uncomment and run this section if you genuinely want to start over
-- on authentication as well. Doing this logs everyone out immediately and
-- deletes every account, including your own — you will need to visit
-- install.php again afterward to create a fresh admin account (see
-- README.md §3, "Setup"). There is no undo.
-- =====================================================================
-- SET FOREIGN_KEY_CHECKS = 0;
-- TRUNCATE TABLE users;
-- SET FOREIGN_KEY_CHECKS = 1;
-- SELECT 'User accounts wiped. Run install.php again to create a new admin.' AS status;
