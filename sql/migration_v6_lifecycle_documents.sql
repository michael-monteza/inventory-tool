-- =====================================================================
-- Service IT+ | IT Asset Inventory — Migration v6
-- Adds the asset lifecycle document module: allocation, transfer, return,
-- turnover (offboarding/single-asset), pull-out permits, and disposal —
-- each generating a branded PDF (see includes/pdf_writer.php,
-- includes/lifecycle_pdf.php). Adds a lifecycle_status column to
-- machines/it_assets and two new tables.
--
-- Safe to run once against an existing serviceit_inventory database.
-- =====================================================================
USE serviceit_inventory;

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
