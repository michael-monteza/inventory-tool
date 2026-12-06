# Phase 1 Prompt: Database Architecture & Migration

Act as a Senior Database Administrator. Based on our EAM System Prompt, generate the complete MySQL database migration script (`migration.sql`).

Requirements:
1. Include `CREATE TABLE IF NOT EXISTS` statements for:
   - `employees` (id, emp_id, full_name, email, department, position, status)
   - `assets` (id, asset_tag, serial_number, category, brand, model, condition_status, current_status)
   - `asset_hardware_specs` (asset_id, cpu, ram, storage, gpu, os, accessories_json)
   - `asset_allocations` (id, transaction_no, asset_id, employee_id, assigned_by, assigned_date, return_date, status)
   - `asset_transfers` (id, transaction_no, asset_id, from_employee_id, to_employee_id, processed_by, transfer_date, reason)
   - `turnover_checklists` (id, checklist_no, employee_id, asset_id, type [EMPLOYEE_OFFBOARDING | SINGLE_ASSET], physical_condition, data_wiped, components_json, inspect_by, inspect_date)
   - `pullout_permits` (id, permit_no, asset_id, employee_id, purpose, destination, valid_from, valid_until, approved_by, gate_cleared)
   - `asset_disposals` (id, asset_id, disposal_type [DISPOSAL | RETIREMENT], reason, salvage_value, approved_by, disposal_date)
2. Enforce foreign key constraints with ON DELETE CASCADE or RESTRICT where appropriate.
3. Include proper database indexes for high-frequency search fields (`asset_tag`, `serial_number`, `emp_id`).
4. Include sample `INSERT` seed data for testing all 6 workflows.
