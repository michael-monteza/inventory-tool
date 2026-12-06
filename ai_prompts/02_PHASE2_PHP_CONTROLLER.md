# Phase 2 Prompt: PHP Backend Controllers & Security Layer

Act as a Senior Backend PHP Developer. Based on our database schema and EAM System Prompt, write the complete server-side controller script (`AssetController.php`).

Requirements:
1. Use PHP 8.x with Object-Oriented Programming (OOP) and `PDO` for database access.
2. Wrap all record creations and updates inside PDO transactions (`$pdo->beginTransaction()`, `$pdo->commit()`, `$pdo->rollBack()`).
3. Create controller methods for:
   - `allocateAsset(array $data)`
   - `transferAsset(array $data)`
   - `processTurnoverChecklist(array $data)`
   - `generatePulloutPermit(array $data)`
   - `disposeOrRetireAsset(array $data)`
4. For `processTurnoverChecklist`:
   - Handle Mode A (Employee Offboarding): Retrieve and update status for ALL assets assigned to the employee.
   - Handle Mode B (Single Asset): Retrieve and update status for a single asset ID.
5. Include JSON error handling responses (`http_response_code` and `json_encode(['success' => false, 'message' => ...])`).
