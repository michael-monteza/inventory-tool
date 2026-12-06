# Service IT+ | IT Asset Inventory System

A PHP + MySQL + JavaScript web application for tracking company laptops/desktops,
who they're assigned to, what's installed on them, and every change detected
over time — fed by a PowerShell collection script you run on each machine.

Branding follows the Service IT+ Brand Guidelines (Apr 2024): Poppins
typography, the Light Orange (`#F16A21`) / Astronaut Navy (`#2D307A`) / Grey
(`#979897`) palette, and the plus-icon motif.

---

## 1. What's included

```
serviceit-inventory/
├── agent/
│   └── Collect-MachineInventory.ps1   ← run this on each PC
├── api/
│   └── upload_handler.php             ← receives one scan JSON per request
├── assets/                            ← css/js/logo
├── includes/                          ← db, auth, shared functions, header/footer
├── sql/
│   └── schema.sql                     ← import this first
├── storage/scans/                     ← archived raw scan files (not web-accessible)
├── install.php                        ← run once, then delete
├── index.php                          ← dashboard
├── machines.php / machine_detail.php  ← inventory list + per-machine tabs
├── employees.php                      ← employee directory & assignment source
├── upload.php                         ← drag-and-drop bulk upload UI
├── change_log.php                     ← global audit trail
└── users.php                          ← admin: manage web app logins
```

## 2. Server requirements

- PHP 8.0+ with `pdo_mysql` extension
- MySQL 5.7+ / MariaDB 10.3+
- Apache or Nginx with `.htaccess` support (or equivalent config) — two
  `.htaccess` files ship inside `includes/` and `storage/` to block direct
  access to those folders; if you're on Nginx, add matching `location` blocks
  that return 403 for `/includes/` and `/storage/`.

## 3. Setup

1. **Upload the files** to your web root (e.g. `/var/www/inventory`).
2. **Create the database:**
   ```bash
   mysql -u root -p < sql/schema.sql
   ```
3. **Create a dedicated MySQL user** (least privilege) and grant it access to
   `serviceit_inventory` only, then edit `includes/config.php` with those
   credentials.
4. **Run `install.php` once** in your browser (e.g.
   `https://yourserver/inventory/install.php`). It creates the default
   `admin` account and shows you a randomly generated password **once**.
   Write it down, then **delete `install.php`** (or move it outside the web
   root) — it refuses to run again once a user exists, but there's no reason
   to leave it reachable.
5. Log in at `login.php`, go to **Users**, and create named accounts for your
   technicians (the shared `admin` account is a bootstrap account, not meant
   for daily use).

## 4. Running the PowerShell agent

On each machine (elevated PowerShell recommended, so `Get-HotFix` and
per-user registry hives are fully visible):

```powershell
powershell -ExecutionPolicy Bypass -File .\Collect-MachineInventory.ps1
```

This writes `<hostname>_<timestamp>.json` in the current folder. To collect
into a shared network folder instead:

```powershell
.\Collect-MachineInventory.ps1 -OutputFolder "\\fileserver\it-scans\"
```

Roll it out via Group Policy startup script, an RMM tool's script deployment,
or a scheduled task — whatever fits your environment. Anthropic did not
build a fleet-wide deployment mechanism into the script itself; it's a
single-machine collector by design so it can slot into whatever delivery
method Service IT+ already uses.

## 5. Two accepted upload formats

You don't have to run the PowerShell agent to get a machine into the system —
**`.txt` DxDiag exports work directly**, produced on any Windows PC via:

```
dxdiag → "Save All Information..." → save as .txt
```

| Format | Captures |
|---|---|
| `.json` (PowerShell agent) | System info, installed software, installed patches, disks, network adapters |
| `.txt` (DxDiag export) | System info + display adapters/monitors only |

Both are handled by the same **Upload Scans** page and the same
`api/upload_handler.php` endpoint — it sniffs the file extension and content
to decide which parser (`includes/dxdiag_parser.php` vs plain `json_decode`)
to use.

**Uploading a DxDiag.txt never erases data a PowerShell scan already
recorded.** The ingest logic only touches the categories a given upload
actually reports (see `ingest_scan()` in `includes/functions.php`) — a
software/patch/disk/network category with no data in the current upload is
left untouched rather than being diffed against an empty list.

**Matching caveat when mixing the two formats:** DxDiag doesn't expose a
BIOS serial number, and its own "Machine Id" line is a Windows *telemetry*
identifier — a different namespace than the PowerShell agent's SMBIOS
hardware GUID. So a DxDiag.txt upload matches to an existing machine by
**hostname only**. If you plan to scan the same fleet with both formats,
keep hostnames stable (renaming a PC between scans will create a second
machine record).

## 6. Uploading scans (single or bulk)

Go to **Upload Scans** in the web app and drag in one file or a whole folder
of `.json` files at once.

**Important — this was built to survive renamed files:** matching a scan to
a machine record does **not** depend on the filename. Each file is matched
using, in priority order:

1. `machine_guid` (the hardware UUID — most reliable, survives reimaging in
   most cases)
2. `serial_number` (from BIOS — survives OS reinstalls)
3. `hostname` (last resort — breaks if a PC is renamed)

So whether your process is "upload the files exactly as the script named
them" or "collect everything into one folder and rename each file to the
employee's name first," both work identically. A machine seen for the first
time is created automatically.

## 7. Change tracking

Every scan is diffed against the machine's last known state. Differences are
written to `change_log` and shown two ways:

- **Machine Detail → Change History tab** — history for one machine
- **Change History (sidebar)** — the full audit trail across all machines,
  filterable by category (system / software / patch / hardware / assignment
  / status)

Tracked automatically from scans: hostname, serial number, manufacturer/model,
BIOS version, OS name/version/build, CPU, RAM, domain, last logged-in user,
software installed/removed, and patches installed/removed.

Tracked automatically from the UI: employee (re)assignment, status changes
(active/spare/repair/retired), and asset tag edits.

Raw JSON for every scan is also kept (in `machine_scans.raw_json` and
mirrored as a file under `storage/scans/`) so you can always re-derive
anything the diff logic didn't explicitly track.

## 8. Security notes before going to production

- Change `DB_PASS` in `includes/config.php`; don't use a root MySQL account.
- Delete `install.php` after first use.
- Serve over HTTPS and uncomment the `session.cookie_secure` line in
  `includes/config.php`.
- The default admin password is randomly generated at install time — there
  is no hardcoded password anywhere in this codebase.
- Consider restricting who can reach `upload.php` / `api/upload_handler.php`
  to your IT team's network if the app is exposed beyond your LAN/VPN.

## 9. Customizing the brand assets

`assets/img/logo-mark.svg` is a simplified recreation of the Service IT+
mark (orange bar + navy plus) in the exact brand colors, built for this app
since the original raster logo file wasn't available to embed directly.
Swap in the real logo file from your brand kit at any time — just replace
that SVG (or point `includes/header.php` / `login.php` at a PNG instead).

## 10. Security & services data (new in this update)

The agent script now also collects, per machine:

| Data | Where it shows | Diffed into Change History? |
|---|---|---|
| Antivirus products, BitLocker volumes, firewall profiles | Security tab | No — snapshot only |
| TPM present, Secure Boot enabled, pending reboot | Overview tab | **Yes** (category `security`) |
| Local Administrators group membership | Security tab | **Yes** — added/removed is logged |
| Physical disk health (S.M.A.R.T. status) | Hardware tab | **Yes** — health changes are logged |
| Listening TCP ports, running services | Services & Ports tab | No — snapshot only, too routine to diff |
| Battery health/charge/design vs. full capacity | Hardware tab | No — snapshot only |

**If you already have a database from before this update**, run
`sql/migration_v2_security.sql` once instead of re-importing the whole
schema — it only adds what's new (new columns on `machines` /
`machine_network`, the `security` category on `change_log`, and eight new
tables). If any single statement errors with "Duplicate column" or "Table
already exists," that piece was already applied — skip it and run the rest.

**Access note:** listening ports, running service accounts, and local admin
membership are meaningful security telemetry about each machine. If this
app is reachable beyond your IT team, consider restricting who can view the
Security and Services & Ports tabs (currently any logged-in role can) —
that's a `require_role()` call away in `machine_detail.php` if you want to
scope it to `admin`/`technician` only.

## 11. Don't let scan output sit inside your web root

The agent script defaults to writing its `.json` file into the **current
directory** (see §4). If you run it from inside a folder under your web
server's document root — e.g. `C:\xampp\htdocs\...\agent\` — those files
become fetchable by URL, unauthenticated, and they contain real security
data (local admin names, service accounts, listening ports, BitLocker/AV
status).

`agent/.htaccess` now blocks direct access to that folder as a safety net,
but the better fix is to never write scan output under `htdocs` in the
first place:

```powershell
.\Collect-MachineInventory.ps1 -OutputFolder "C:\ITScans\"
```

Point it at any folder outside your web root — a local `C:\ITScans\`, a
shared network path, wherever — then drag those files into the **Upload
Scans** page manually. If you've already generated files inside `htdocs`,
delete them from that folder now (they're archived safely inside the app's
database and `storage/scans/` once uploaded, so nothing is lost by removing
the originals).

## 12. Direct upload from the PowerShell agent (no manual drag-and-drop)

The agent script can now optionally push its scan straight to the server
instead of you dragging the `.json` file into the Upload Scans page. After
it writes the file locally, it asks:

```
Upload this scan to the server now? (Y/N)
```

If yes, it posts the payload to `api/agent_upload.php` and prints
`Upload completed.` on success — then opens the output folder in Explorer
either way, so the file is easy to find whether or not you uploaded it.

**Setup required before this works:**

1. Generate a random secret and set it in **both** places:
   - `includes/config.php` → `AGENT_API_KEY`
   - the script's `-ApiKey` parameter default (or paste it in when prompted
     — if you leave the script's default untouched, it'll ask for the key
     at upload time instead of silently failing)
2. Set the script's `-ServerUrl` default to your actual
   `.../api/agent_upload.php` address, e.g.
   `http://192.168.1.10/inventory/api/agent_upload.php`.

**Why an API key instead of a login?** The script runs unattended on a
technician's PC with no browser session to carry, so it can't use the same
cookie-based auth the web pages use. `api/agent_upload.php` checks a shared
secret (`X-API-Key` header) instead — but that's genuinely weaker than a
per-user login: it's one secret embedded in a script that lives on every
machine you scan, so anyone who can read the script can read the key.
Mitigate this the way you would any shared-secret integration:
- Restrict network access to `api/agent_upload.php` to your IT
  subnet/VPN if the server is reachable beyond your LAN.
- Serve over HTTPS in production so the key isn't sent in the clear.
- Rotate the key if a laptop carrying the script is lost or decommissioned.

**What this endpoint does and doesn't change:** `api/agent_upload.php`
runs through the identical `ingest_scan()` pipeline as the browser upload —
same machine matching, same diff/change-tracking, same on-disk archive
under `storage/scans/`. The only thing different from a manual upload is
how the request authenticates; nothing about validation is relaxed. It also
does not accept DxDiag `.txt` files — it's JSON-only, matching what the
agent script itself produces.

## 13. Network discovery scans (nmap-style subnet sweeps)

A third upload format is now accepted: a network-discovery scan reporting
many *other* devices found on the network (routers, printers, IoT gear,
other PCs) rather than one machine's own self-report — e.g. output from a
subnet-sweeping PowerShell script using nmap or async pings.

**Expected shape** (top-level `devices` array, no `system.hostname`):
```json
{
  "scan_time": "2026-09-26T12:58:28",
  "scanner_host": "MIKEMONTEZAHP15",
  "target_subnets": ["192.168.0.0/24"],
  "total_hosts_found": 12,
  "devices": [
    {
      "ip_address": "192.168.0.1",
      "mac_address": "34:60:F9:4D:67:76",
      "vendor": "TP-Link Systems",
      "hostname": "Unknown",
      "device_type": "Network Gear / Web Device",
      "open_ports": [{ "port": 80, "protocol": "tcp", "service": "http" }],
      "status": "Online"
    }
  ]
}
```

Drop it into the same **Upload Scans** page as everything else — the
handler tells it apart from a machine scan automatically by its shape.
Discovered devices show up under **Network Devices** in the sidebar, with
their own detail page (open ports, change history) separate from the
Machines list.

**Matching logic**: a device is matched across scans by MAC address when
it's a real MAC. When it isn't (`"N/A (Local Host)"`, `"Unknown"`, etc. —
which your sample data shows repeating across *several different IPs* in
one scan), it falls back to matching by IP address instead, since that
placeholder string can never safely identify one specific device. This
means a device with no resolvable MAC that later gets a new DHCP lease
will be recorded as a new device rather than recognized as the same one —
an inherent limitation of discovery-only scanning without an agent
installed, not something worth working around with guesswork.

**What's tracked as a change**: a device's first appearance, and any open
port being added or removed (security-relevant, same reasoning as physical
disk health and local admins for machines). Hostname/vendor/device-type/IP
changes are logged too. A device that simply doesn't appear in a later scan
is *not* automatically marked offline — a scan might only cover one subnet
at a time, so absence doesn't reliably mean "gone."

**Connecting discovery to inventory**: if a discovered device turns out to
be one of your already-inventoried PCs, open its detail page and use
**Link to Inventoried Machine** to connect the two records together.

If you already have a live database, run `sql/migration_v3_network_discovery.sql`
once to add the four new tables (`network_scans`, `discovered_devices`,
`discovered_device_ports`, `network_change_log`) without touching anything
else.

## 14. General IT assets (non-scannable, non-network-discoverable items)

Not everything is a PC you can scan or a device nmap can find — monitors,
UPS units, older printers, software licenses, peripherals, furniture. The
**IT Assets** page covers these, populated either one at a time or in bulk
via an Excel/CSV import.

**Adding assets:**
- **Manually** — the form on `assets.php` itself.
- **In bulk** — `asset_import.php`: download the template, fill it in,
  upload it back. Both `.xlsx` and `.csv` are accepted.

**Template columns** (also shown as a sample row in the downloaded file):
Asset Tag, Serial Number, Asset Type, Manufacturer, Model, Description,
Purchase Date, Warranty Expiry, Vendor, Cost, Location, Status, Condition,
Assigned Employee Number, Notes.

**Matching on import** (for safe re-imports without creating duplicates):
Serial Number first, then Asset Tag. A row with **neither** is skipped —
there'd be no reliable way to recognize that same asset again on a future
re-import, so rather than silently create an orphaned duplicate every time
you re-upload the sheet, the row is flagged instead. Blank cells never
overwrite existing data — only columns with an actual value in them update
anything on a matched row.

**Employee assignment during import** uses the Assigned Employee Number
column against `employees.employee_number` (falling back to `email`). If it
doesn't match anyone, that one row is still imported — just left
unassigned, with a warning shown in the results table.

**No Composer, no PhpSpreadsheet**: `includes/xlsx.php` is a small,
dependency-free reader/writer built on PHP's built-in `ZipArchive` and
`SimpleXML` (an .xlsx is just a zip of XML files) — it handles the plain
one-sheet-of-text-and-numbers case this feature needs, not formulas,
styles, or multiple sheets. If your PHP build doesn't have the `zip`
extension enabled, the CSV path still works with zero dependencies at all.

**Change tracking**: every create/update — manual or via import — is
logged to `asset_change_log`, viewable on each asset's detail page, tagged
by source (`manual` vs `import`) so you can tell which came from a
spreadsheet re-upload versus someone editing a record directly.

## 15. Assigning network devices to an employee

Discovered network devices (from §13) can now also be assigned to an
employee, separately from linking them to an inventoried machine — useful
for a personal IP phone, a desk printer, or similar. Set it from the
**Assigned Employee** panel on a device's detail page; it shows up as a
column on the Network Devices list and is logged to that device's change
history the same way machine assignment is.

If you have an existing database, run `sql/migration_v4_assets_and_device_assignment.sql`
to add the `employee_id` column to `discovered_devices` and the two new
`it_assets` / `asset_change_log` tables.

## 16. Search, sort, filter, pagination, bulk status tagging, and global search

Machines, Network Devices, and IT Assets all now share the same list
behavior, built on `includes/listing_helper.php`:

- **Column sorting** — click any underlined column header to sort by it;
  click again to reverse direction. An arrow (▲/▼) marks the active sort.
- **Pagination** — 25 rows per page by default; change it via the
  "X / page" dropdown (10/25/50/100). Prev/Next and numbered page links
  preserve your current search, filters, and sort.
- **Bulk status tagging** — tick rows (or the header checkbox for all of
  them), pick a status from the bar that appears, and apply it to every
  selected row at once. **There is no delete anywhere in this app** — bulk
  actions only ever tag status, logged to that record's change history the
  same as a single manual edit would be.
  - Machines: active / spare / repair / retired
  - IT Assets: active / spare / repair / retired / disposed
  - Network Devices: a separate **Triage Status** (New / Reviewed /
    Ignored) — deliberately *not* the same `status` field a scan reports
    (that one means "Online," and the next scan would just overwrite
    whatever you'd bulk-tagged there). Triage status is yours to manage
    independently, e.g. marking known-harmless devices "Ignored" so they
    stop cluttering your attention.

**Global search** — the search box in the top bar of every page (not the
per-page search/filter forms) searches across machines, network devices, IT
assets, and employees simultaneously, grouped by category on one results
page.

**"Back to results"** — every "View" link from a list or from global search
carries the exact list state you came from (search term, filters, sort,
page) as a `return` parameter. Each detail page shows a **← Back to
results** button that returns you there precisely, instead of dumping you
back on an unfiltered, unsorted, page-1 list.

## 17. Employee Number (renamed from "Code") and employee import

The field previously labeled "Employee Code" is now **Employee Number**
throughout the UI — and the underlying database column was renamed too
(`employees.employee_code` → `employees.employee_number`), not just
relabeled. It has always been, and remains, **manually entered** — nothing
in this system auto-generates it; the Add/Edit Employee form says so
directly on the field.

**Sorting employees**: the Employees list can be sorted by First Name, Last
Name, Employee Number, Department, or Status — click the column header.

**Importing employees in bulk**: `employee_import.php` works exactly like
the IT Asset import (§14) — download the `.xlsx` template, fill it in,
upload it back (`.xlsx` or `.csv` both accepted). Template columns:
Employee Number, First Name, Last Name, Email, Department, Position, Site /
Location, Status. Matching for updates uses Employee Number first, then
Email — a row with neither is skipped rather than risking duplicate
employee records on a re-import. First Name is the only field that's
outright required.

**If you have an existing database**, run
`sql/migration_v5_employee_number_and_triage.sql` — it renames the column
(preserving existing data and its unique constraint) and adds the
`triage_status` column to `discovered_devices` for §16's network-device
bulk tagging.

## 18. Asset Lifecycle Documents (allocation, transfer, return, turnover, pull-out, disposal)

Generates branded, downloadable PDF forms for the standard asset custody
lifecycle — no browser print dialog, no external PDF library. Reachable
from **Lifecycle Documents** in the sidebar, or via a **📄 Generate
Document** button on any machine's or IT asset's detail page.

**The six document types**, each producing its own PDF with the required
signature blocks:

| Document | Signatures | Notes |
|---|---|---|
| Asset Allocation | Employee/Custodian, IT Releasing Officer, HR/Audit | Sets the asset's lifecycle status to `ASSIGNED` |
| Asset Transfer | Receiving Employee, IT Releasing Officer, HR/Audit | Moves the asset to a new employee/location; status → `TRANSFERRED` |
| Asset Return | Employee/Custodian, IT Receiving Officer, HR/Audit | Clears the assignment; status → `RETURNED` |
| Turnover Checklist — Single Asset | Employee/Custodian, IT Inspecting Officer, HR/Audit | Includes a component-by-component verification table (unit, charger, battery, keyboard, mouse, case, dongles, cables) |
| Turnover Checklist — Employee Offboarding | Employee/Custodian, IT Inspecting Officer, HR/Audit | Auto-fetches **every** machine and IT asset currently assigned to the selected employee into one itemized checklist |
| Asset Pull-Out Permit | Employee/Requestor, IT Releasing Officer, **Security/Gate Clearance Officer** | The only document with a validity date range and a security sign-off |
| Asset Disposal & Retirement | IT Releasing Officer, HR/Audit | Captures reason and residual/salvage value; status → `DISPOSED` (or the machine's own `status` → `retired`) |

**No PDF library required.** Per this project's standing rule against
Composer dependencies (see §14 for the same reasoning applied to Excel),
`includes/pdf_writer.php` writes the PDF file's own object structure
directly — text, wrapped paragraphs, ruled tables with header/alternating
rows, and signature lines, using only the built-in Helvetica font every PDF
reader already supports (no embedded fonts, no images). It was verified
with `qpdf --check` and by rendering to an image before anything was built
on top of it.

**Branding**: these documents use the exact palette from the EAM spec —
Deep Navy `#1E293B` headers/table headers, Corporate Blue `#2563EB`
accents, Soft Gray `#F8FAFC` alternating rows, Light Slate `#E2E8F0`
dividers — which is intentionally different from the app's own on-screen
Service IT+ orange/navy branding, since these are formal custody documents
meant to look like standard corporate paperwork, not the web app's UI.

**Two status fields, on purpose — don't confuse them.** `machines.status` /
`it_assets.status` (active/spare/repair/retired/disposed) is the
*operational* field already driving the dashboards, filters, and bulk
actions from §16. `lifecycle_status` (`IN_STOCK` / `ASSIGNED` /
`TRANSFERRED` / `RETURNED` / `PULLOUT_APPROVED` / `DISPOSED` / `RETIRED`)
is a separate, *document-driven* field that only changes when a lifecycle
document is generated — it exists so "what does this document say happened
to the asset" and "what state is IT currently tracking this asset in day
to day" can each be queried on their own terms.

**Simplifications made, worth knowing about:**
- The Single-Asset Turnover checklist lists a fixed standard set of
  components (Main Unit, Power Adapter, Battery, Keyboard, Mouse, Case,
  Dongles, Cables, Other) with checkboxes and one shared condition/remarks
  field, rather than a fully data-driven per-component form — extending
  this to capture per-component pass/fail notes individually is a
  reasonable next step if you need it, but wasn't built here to keep the
  first version shippable.
- Officer fields (Releasing/Approving/Security) are free-text names, not
  looked up against `users` or `employees` — these documents are often
  signed by people who aren't necessarily system users.
- Document numbers (e.g. `ALC-2026-0001`) are generated by counting
  existing rows of that type for the current year — fine at this
  application's scale, but not gap-free/collision-proof under truly
  concurrent creation. If you ever need audit-grade sequential numbering,
  that would want a dedicated counter table with row locking.
- PDFs are generated once, at creation time, and stored under
  `storage/lifecycle_pdfs/` (protected the same way `storage/scans/` is —
  never directly web-accessible). Re-downloading serves the stored file
  rather than re-rendering it, so a document's content stays fixed even if
  the underlying asset record changes later — appropriate for something
  functioning as a signed paper trail.

**If you have an existing database**, run
`sql/migration_v6_lifecycle_documents.sql` — adds `lifecycle_status` to
`machines`/`it_assets` and the two new tables
(`asset_lifecycle_events`, `asset_lifecycle_event_items`).
