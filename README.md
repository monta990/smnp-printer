<p align="center">
  <img src="logo.png" width="136" alt="SMNP Printer logo">
</p>

<h1 align="center">SMNP Printer</h1>

<p align="center">
  <strong>Network printer monitoring, diagnostics and native GLPI synchronization</strong>
</p>

<p align="center">
  <a href="https://github.com/monta990/smnp-printer/actions/workflows/ci.yml"><img src="https://github.com/monta990/smnp-printer/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <img src="https://img.shields.io/badge/PHP-8.6%20CI%20tested-777BB4?style=flat-square" alt="PHP 8.6 CI tested">
  <img src="https://img.shields.io/badge/Platform-Windows%20Server%20%7C%20IIS-0078D4?style=flat-square" alt="Windows Server and IIS">
  <img src="https://img.shields.io/badge/SNMP-v1%20%7C%20v2c%20%7C%20v3-1685D1?style=flat-square" alt="SNMP versions">
  <img src="https://img.shields.io/badge/GLPI-REST%20API%20V1-3A6EA5?style=flat-square" alt="GLPI REST API V1">
  <img src="https://img.shields.io/badge/Database-SQLite-003B57?style=flat-square" alt="SQLite">
</p>

---

## Overview

**SMNP Printer** is a standalone PHP application for managing and monitoring network printers through SNMP and synchronizing verified printer telemetry with GLPI.

It brings printer inventory, reusable SNMP profiles, manufacturer-specific diagnostics, counters, consumable levels, synchronization history and operational alerts into one web interface. GLPI remains the system of record for printer assets and native reporting: SMNP Printer uses the **GLPI REST API V1** and standard GLPI resources rather than writing directly to the GLPI database or installing a companion plugin.

The documented deployment target is **Windows Server, IIS and PHP FastCGI**, with a local SQLite database. Printer queries use SNMP read operations only; the application does not change printer configuration.

> **This is a standalone application, not a GLPI plugin.** Only the application's public directory should be exposed by IIS. Its application code, database migrations and persistent storage must remain outside the web root.

## Features

| Area | Capabilities |
|---|---|
| **Printer inventory** | Register, edit, enable, disable and search printers by name, IP address or location. Supports IPv4 and IPv6. |
| **SNMP profiles** | Reusable per-printer profiles for SNMPv1, SNMPv2c and SNMPv3, including timeout, retries, security level, authentication, privacy and optional context settings. |
| **Diagnostics** | Inspect device identity, OIDs, counters, network interfaces, consumables and vendor-specific responses without exposing stored communities or passphrases. |
| **Manufacturer support** | Standard Printer-MIB plus tested vendor MIB integrations for supported Canon, HP, Samsung, Xerox, Lexmark, Zebra, Brother, Kyocera, Ricoh, Konica Minolta, Sharp, Epson, OKI and Pantum devices. Actual data depends on model, firmware and SNMP access. |
| **GLPI asset synchronization** | Match an existing native Printer asset by verified serial number, with a carefully constrained MAC-to-UUID fallback when the serial is unavailable. |
| **Counters and history** | Update the current printer counter and native daily PrinterLog records, preserving the meaning and unit of each reported metric. |
| **Consumables** | Synchronize measurable levels to Printer_CartridgeInfo and optionally look up or create supported cartridge catalogue models and compatibilities. |
| **Automatic tickets** | Optional consumable-low and SNMP-unreachable alerts using native GLPI Ticket and Item_Ticket resources. Tickets inherit responsible user, technician and location from the verified Printer asset, plus an optional ITIL category from the assigned SNMP profile. |
| **Scheduling** | Run synchronization for one printer, all active printers or through a Windows Task Scheduler worker. |
| **Auditability** | Keep local diagnostic, synchronization and scheduled-run history in SQLite, with read-back verification for GLPI writes. |

### Architecture

```mermaid
flowchart LR
    P[Network printers] -->|SNMP GET / WALK| W[SMNP Printer web app]
    W <--> DB[(Local SQLite)]
    W -->|GLPI REST API V1| G[GLPI]
    T[Windows Task Scheduler] -->|PHP CLI worker| S[Scheduled sync service]
    S --> W
```

Manual, bulk and scheduled synchronization use the same registered-printer synchronization logic and GLPI configuration. A shared lock prevents overlapping operations from writing the same local state concurrently.

### SNMP monitoring

- Create multiple named profiles and assign a profile independently to each printer.
- Optionally enter the numeric GLPI ITIL category ID on each profile. Printers using that profile inherit the category on automatic tickets; 0 keeps GLPI's default.
- Use SNMPv1 or SNMPv2c read-only communities, or SNMPv3 with <code>noAuthNoPriv</code>, <code>authNoPriv</code> or <code>authPriv</code>.
- Query standard Printer-MIB values and supported manufacturer extensions.
- Display the raw values and OIDs used to interpret counters, supply levels, network interfaces and device identity.
- Preserve unknown or unsupported values as unavailable. Missing values and Printer-MIB negative sentinels are not converted into invented zeroes or percentages.
- Keep page counts, print counts, copy/scan/fax counters and component-life metrics separate unless their documented semantics establish that they are equivalent.

SNMP monitoring is read-only. The application does not issue SNMP SET operations, reset counters, reboot printers or change device settings.

### Native GLPI integration

SMNP Printer uses **GLPI REST API V1 only**. Depending on the GLPI installation, the configured endpoint normally ends in <code>/api.php/v1</code>; older installations may expose <code>/apirest.php</code>.

| Native GLPI resource | Purpose |
|---|---|
| <code>Printer</code> | Locate and re-verify an existing printer asset; update the current cumulative counter when its source is valid. |
| <code>PrinterLog</code> | Create or update the native daily counter-history point. |
| <code>Printer_CartridgeInfo</code> | Synchronize measurable cartridge and consumable properties. |
| <code>Manufacturer</code>, <code>CartridgeItem</code> and compatibility resources | Search the native cartridge catalogue and optionally create supported catalogue models and compatibility records. |
| <code>Ticket</code> and <code>Item_Ticket</code> | Create, associate, verify and update automatic tickets for supported alert episodes. |

#### Asset identity and write safeguards

1. A valid serial number reported by the printer is the primary identity.
2. If the serial is unavailable, a MAC address may be used only when it can be tied to exactly one SNMP interface whose IP matches the printer's configured IP.
3. That MAC is compared with the existing native <code>Printer.uuid</code> value. The application does not write or change the UUID.
4. The search must return one unambiguous asset. The application then reads the individual Printer record again and verifies its identity before writing.

If identity cannot be verified, the application fails closed for that asset. It does not create GLPI printers or overwrite the asset's name, serial number, UUID, model, manufacturer, location or status.

#### Counters, PrinterLog and consumables

- The current counter is updated only from a cumulative metric with a verified meaning and unit.
- The daily PrinterLog point uses GLPI's date, not the IIS server's local calendar date.
- Independent counters are not added together. Scanner, copier, fax, duplex, label and component-life metrics remain separate unless an explicit mapping is documented and tested.
- Consumable percentages are sent only when the device reports a percentage or when a valid level and capacity make the calculation meaningful.
- Unknown, missing and negative sentinel values are not written as fabricated percentages.
- Existing cartridge inventory is not installed, consumed or adjusted by this application.

Native GLPI PrinterLog charts remain GLPI's responsibility. SMNP Printer supplies native data; it does not install a GLPI chart plugin or modify GLPI core files.

### Automatic synchronization and alerts

Automatic features are optional and are evaluated during the existing synchronization cycle. They do not create a separate SNMP polling service.

**Scheduled synchronization**

- The default interval is 60 minutes.
- Available intervals are 15, 30, 60, 120, 240, 480 and 1,440 minutes.
- The Windows task starts the PHP CLI worker every minute; the worker checks the saved interval and runs only when the next cycle is due.
- Only enabled printers are included. A failure on one printer does not prevent the remaining active printers from being processed.

**Consumable alerts**

- Disabled by default.
- Default activation threshold: 15% remaining; configurable from 1% to 99%.
- Default recovery threshold: 25% remaining; configurable from 1% to 100% and required to be higher than the activation threshold.
- Printer-MIB class-4 receptacles are treated as **free space remaining**, not as the amount of waste already collected.
- A single alert episode does not create repeated tickets. When recovery is reached, SMNP Printer first adds and verifies a public follow-up naming the installed consumable and its current SNMP percentage; only then does it close the tracked ticket.
- If the follow-up cannot be stored and verified, the ticket remains open and the follow-up is retried on subsequent syncs. A stable reference prevents duplicate notes after ambiguous API responses.
- This sequence applies to future closes; tickets already closed by an earlier release are not modified retroactively.
- GLPI status 5 is reported as **solved**; status 6 is reported as **closed**. A confirmed close is not sent repeatedly if a technician later reopens the ticket.
- Pending ticket association, follow-up or closure outcomes remain visible and are retried under the documented recovery rules.

Each printer has an independent switch that controls the **creation of new consumable tickets**. Turning that switch off does not stop SNMP polling, GLPI telemetry synchronization or recovery processing, and it does not prevent the closure of an existing ticket.

**SNMP-unreachable alerts**

- Disabled by default.
- Default threshold: 3 consecutive synchronization failures; configurable from 1 to 20.
- A ticket is created only when a previous successful GLPI synchronization has saved the printer's GLPI asset ID and the asset can still be verified.
- The ticket is associated through Item_Ticket. When SNMP responds again, the local failure counter resets; the existing unreachable ticket is not automatically closed.

A timeout does not prove that a printer is powered off. It can also indicate a wrong SNMP community or user, a blocked UDP port, a network issue or a temporary loss of connectivity.

## Requirements

### Application server

| Requirement | Notes |
|---|---|
| Windows Server and IIS | Documented production deployment model. |
| PHP FastCGI | Configure the IIS Application Pool to use the intended PHP runtime and php.ini. |
| PHP extensions | Enable <code>curl</code>, <code>mbstring</code>, <code>pdo_sqlite</code>, <code>sqlite3</code> and <code>snmp</code>. |
| Cryptography | Enable Sodium or OpenSSL for authenticated encryption of stored secrets. |
| Password hashing | Argon2id support must be available through PHP's password hashing implementation. |
| Net-SNMP | Required by the PHP SNMP extension; supported SNMPv3 algorithms depend on the installed Net-SNMP build. |
| PHP CLI | The same required extensions must be enabled in CLI PHP when scheduled synchronization is used. |

The CI workflow currently validates the application with the latest stable PHP 8.6 runtime. Confirm the actual FastCGI and CLI versions independently; IIS and the command line can load different php.ini files.

No Composer installation, PHP vendor directory, Node.js runtime or external JavaScript package installation is required to run the application.

### Network connectivity

- From the application server to each printer: the configured SNMP port, normally UDP 161.
- From the application server to GLPI: the configured HTTP or HTTPS endpoint.
- For HTTPS, use a certificate chain trusted by the PHP/cURL runtime. Certificate and hostname verification must remain enabled.
- Give the IIS Application Pool identity Modify access to the application's <code>storage</code> directory.
- The Windows scheduled-task identity needs the same storage access and network reachability to printers and GLPI.

### GLPI permissions

Use a dedicated GLPI API account with the permissions required by the features you enable.

| Resource | Required access |
|---|---|
| <code>Printer</code> | Read and update the existing printer asset. |
| <code>PrinterLog</code> | Read and create/update daily history records. |
| <code>Printer_CartridgeInfo</code> | Read and create/update consumable properties. |
| Cartridge catalogue resources | Read access for lookup; create access only when automatic catalogue creation is enabled. |
| <code>Ticket</code> | Create, read and update when automatic tickets are enabled, including requester/assignee actors, location and ITIL category. |
| <code>Item_Ticket</code> | Create and verify the printer-to-ticket relation when automatic tickets are enabled. |
| <code>ITILFollowup</code> | Read ticket follow-up history and create the public recovery note before closing a consumable ticket. |

Effective permissions depend on GLPI profiles, entities and access rules. A successful connection test proves only the connectivity and read operations it performs; it does not validate every write permission.

## Installation

### Deployment package

The package workflow builds a versioned ZIP containing the application files, operator documentation and the README logo. Run the [Package SMNP Printer workflow](https://github.com/monta990/smnp-printer/actions/workflows/package.yml) and download its deployment artifact.

The package is intended to be extracted as one application directory. Do not copy the project root into the IIS public web root.

### Manual deployment

1. Clone the repository or extract the deployment ZIP into a directory outside the public IIS tree, for example:

   ```powershell
   D:\WebApps\smnp-printer
   ```

2. Create an IIS site or application whose **Physical Path** points only to the application's <code>public</code> directory:

   ```text
   D:\WebApps\smnp-printer\public
   ```

3. Configure the IIS Application Pool to use PHP through FastCGI.
4. Enable the required PHP extensions in the php.ini used by FastCGI and recycle the Application Pool.
5. Grant the Application Pool identity Modify permission on:

   ```text
   D:\WebApps\smnp-printer\storage
   ```

6. Prefer HTTPS and restrict access to trusted administrators or management networks.
7. Open the site. On the first launch, the application prompts you to create the administrator account.
8. Create SNMP profiles, register printers and configure the GLPI connection.

The local database and encryption key are created automatically in <code>storage</code> when the application initializes.

## Initial configuration

### 1. Create SNMP profiles

Open **SNMP Profiles** and create one or more profiles.

| Protocol | Configuration |
|---|---|
| SNMPv1 | Read-only community, UDP port, timeout and retries. |
| SNMPv2c | Read-only community, UDP port, timeout and retries. |
| SNMPv3 | Security name, security level, authentication and privacy settings, and optional Context Name / Context Engine ID. |

Save and test a profile before assigning it to printers. Testing a temporary or saved profile does not replace the profile assigned to the printer.

### 2. Register printers

Add each printer with its name, IP address, location and assigned SNMP profile. Use the diagnostic action to confirm that the device responds and to inspect the values exposed by its firmware.

Only enabled printers are included in global and scheduled synchronization.

### 3. Configure GLPI

Open **Configuration → GLPI** and provide:

- The GLPI REST API V1 base URL.
- A GLPI User Token.
- An optional App-Token when required by the GLPI instance.
- The required account permissions for the synchronization features you plan to enable.

Run the connection diagnostic before the first write. Confirm that the printer assets already exist in GLPI and that serial numbers, or the supported MAC-to-UUID fallback, match the physical devices.

The application never creates missing Printer assets automatically.

### 4. Configure the cartridge catalogue

Model lookup and compatibility linking can be enabled independently from automatic model creation. Automatic creation is disabled by default and is limited to supported, identifiable cartridge references reported by the device.

This feature manages catalogue models and compatibilities only. It does not create physical cartridge units or change stock.

### 5. Enable alerts and scheduled synchronization

Start with manual single-printer synchronization and review the resulting GLPI values. Then enable the desired automatic features from **Configuration → GLPI**.

To install the Windows scheduled task, open an elevated PowerShell session in the application directory and run:

```powershell
.\scripts\install-glpi-auto-sync-task.ps1 -PhpPath "C:\PHP\php.exe"
```

The task runs as **SYSTEM** and invokes the PHP CLI worker every minute. The worker uses the interval saved in the application settings and skips runs that are not due. Verify that the task identity can read/write <code>storage</code> and reach the required printers and GLPI endpoint.

To remove the scheduled task:

```powershell
.\scripts\uninstall-glpi-auto-sync-task.ps1
```

Removing the task does not delete the application, its SQLite database or its settings.

## Upgrade and data preservation

**Back up the complete <code>storage</code> directory before every upgrade.**

1. Stop or pause scheduled synchronization while replacing application files.
2. Copy the existing <code>storage</code> directory to a protected backup location.
3. Deploy the new application files. Do not overwrite or delete the existing <code>storage</code> directory.
4. Preserve <code>storage/printers.sqlite</code>, <code>storage/.application-key</code> and any active SQLite WAL/SHM files.
5. Confirm the IIS Application Pool identity still has Modify access to <code>storage</code>.
6. Recycle the Application Pool and open the application. Pending database migrations are applied automatically.
7. Check **Configuration → Application Information** for the database schema, migration history and runtime details.
8. Resume scheduled synchronization after checking the upgrade notes and confirming the intended alert settings.

### Important: review historical consumable tickets before enabling recovery closure

A release that reconciles older recovered consumable episodes may close an open GLPI ticket on the first synchronization whose live SNMP reading reaches the configured recovery threshold. The local historical state may not record whether a technician intentionally left that ticket open or reopened it.

Before deploying such an update, pause the Windows scheduled task or temporarily disable global consumable alerts. Review the affected historical tickets, deploy and validate the application, then resume the selected automation.

The per-printer ticket-creation switch controls new ticket creation; it does **not** disable recovery processing or the closure of an existing ticket.

For an older alert row with no saved GLPI asset binding, a cached linked flag is not sufficient proof of ownership. The application requires GLPI to confirm the exact existing Item_Ticket relation to the current Printer and will not create a retroactive relation when the original asset is unknown. If the original asset binding is saved and matches the current Printer, the application can repair a missing relation, verify it and continue with closure.

Database migrations are versioned and applied automatically. Do not edit a migration that has already been applied to an installation, and do not roll back application files to a version that cannot understand the current database schema.

## Security and data protection

- **Password storage:** administrator passwords are hashed with Argon2id.
- **Secret storage:** SNMP communities, SNMPv3 passphrases and GLPI tokens are encrypted in SQLite using Sodium or AES-256-GCM through OpenSSL.
- **Encryption key:** <code>storage/.application-key</code> is required to decrypt saved credentials. Back it up securely with the database and restrict its NTFS ACLs.
- **Web root:** only <code>public</code> should be exposed by IIS. Never publish <code>app</code>, <code>database</code> or <code>storage</code>.
- **Web sessions:** the application uses CSRF protection, secure session settings, inactivity expiry and login throttling.
- **SNMP:** printer queries are read-only.
- **GLPI writes:** only documented native resources are written, after identity checks; successful writes are read back where the resource supports verification.
- **Transport:** prefer HTTPS. HTTP is accepted for isolated trusted LAN deployments, but GLPI tokens and session data are not encrypted in transit over HTTP.
- **Diagnostics:** communities, tokens and passphrases must not be included in exported diagnostics or shared logs.

The encryption key is not interchangeable between installations. Restoring the SQLite database without its matching key will make previously encrypted credentials unreadable. Never delete or regenerate the key as a troubleshooting shortcut.

## Application data and repository layout

| Path | Purpose |
|---|---|
| <code>public/</code> | IIS web root, front controller and local UI assets. |
| <code>app/</code> | Application services, authentication, SNMP and GLPI integration logic. |
| <code>database/migrations/</code> | Ordered, checksum-verified SQLite schema migrations. |
| <code>bin/glpi-auto-sync.php</code> | CLI worker used by scheduled synchronization. |
| <code>scripts/</code> | Windows Task Scheduler install/uninstall scripts. |
| <code>storage/printers.sqlite</code> | Local printer inventory, settings, profiles, diagnostic history and automation state. |
| <code>storage/.application-key</code> | Local encryption key for stored credentials. |
| <code>tests/</code> | PHP and JavaScript regression tests. |
| <code>logo.png</code> | Project logo used by this README and deployment documentation. |

Include the entire <code>storage</code> directory in the site's encrypted backup plan. The deployment ZIP contains only <code>storage/README.txt</code>, not a live database or encryption key.

## Troubleshooting

| Symptom | What to check |
|---|---|
| The application cannot create or open SQLite | Confirm that the IIS Application Pool can write to <code>storage</code> and that the intended PHP runtime has <code>pdo_sqlite</code> and <code>sqlite3</code> enabled. |
| SNMP tests time out | Verify the printer IP, SNMP version, read-only community or SNMPv3 credentials, UDP port, firewall rules, timeout and retries. |
| SNMP works in a terminal but not in IIS | Compare the PHP versions, php.ini files, loaded extensions and Net-SNMP configuration used by FastCGI and CLI. |
| A GLPI connection test fails | Check the REST V1 endpoint, User Token, optional App-Token, DNS, TLS trust and GLPI API availability. |
| A printer is not matched in GLPI | Verify its exact serial number. When serial is unavailable, inspect the interface IP/MAC diagnostic and the existing GLPI Printer UUID. |
| A GLPI write is skipped | Review the diagnostic identity checks and the API account's effective profile/entity permissions. |
| Scheduled synchronization does not run | Review the Windows task history, task identity, PHP CLI path, CLI extensions, saved interval and the application's automatic-run history. |
| Stored credentials cannot be decrypted | Restore the matching <code>storage/.application-key</code> from the same protected backup as the SQLite database. |

For SNMP issues, use the per-printer diagnostic and inspect the reported OIDs and raw values. For GLPI issues, review the connection diagnostic and the per-printer synchronization history.

## Development and validation

Run the native regression suite with a PHP CLI configuration that has `curl`, `mbstring`, `openssl`, `pdo_sqlite`, `sqlite3` and the native `snmp` extension enabled:

```bash
bash tests/run-php-tests.sh
```

Run the mocked-SNMP suite with a **separate PHP CLI configuration** that keeps `curl`, `mbstring`, `openssl`, `pdo_sqlite` and `sqlite3` enabled but does not load the native `snmp` extension. For example, point `PHPRC` to a dedicated `php.ini` before invoking it:

```bash
PHPRC=/path/to/php-mocked.ini bash tests/run-mocked-snmp-tests.sh
node --check public/assets/app.js
```

Build and inspect the deployment ZIP locally:

```bash
bash .github/scripts/build-package.sh dist
```

GitHub Actions validates PHP syntax and the PHP 8.6 regression suites, mocked SNMP behavior, browser JavaScript checks and package/repository hygiene. The package workflow builds the deployment ZIP as an artifact.

Source-level tests and mocked SNMP responses do not replace a live deployment check. Before production rollout, validate the GLPI account permissions and exercise synchronization with a non-critical printer.

Project history and maintenance documents:

- [Changelog](CHANGELOG.md)
- [Validation notes](https://github.com/monta990/smnp-printer/blob/main/VALIDATION.md)
- [Development rules](https://github.com/monta990/smnp-printer/blob/main/DEVELOPMENT_RULES.md)
- [Current handoff](https://github.com/monta990/smnp-printer/blob/main/HANDOFF.md)

---

<p align="center">
  <strong>SMNP Printer</strong><br>
  <sub>Printer monitoring with verified native GLPI telemetry.</sub>
</p>
