-- =====================================================================
-- Service IT+ | IT Asset Inventory — Migration v5
-- Renames employees.employee_code -> employees.employee_number (label
-- and column both — this field has always been manually entered, never
-- auto-generated), and adds a manual triage_status to network devices
-- for bulk tagging without touching the scan-owned `status` field.
--
-- Safe to run once against an existing serviceit_inventory database.
-- =====================================================================
USE serviceit_inventory;

ALTER TABLE employees
  CHANGE COLUMN employee_code employee_number VARCHAR(40) NULL;

ALTER TABLE discovered_devices
  ADD COLUMN triage_status ENUM('new','reviewed','ignored') NOT NULL DEFAULT 'new' AFTER status;
