# SMNP Printer — Development Rules

## GLPI integration (mandatory)

- SMNP Printer uses only the native GLPI REST API V1. Do not add High-Level API V3, OAuth2 GLPI authentication, API-mode selectors, V3 transports, `PrinterTelemetry` routes or companion GLPI plugins.
- Preserve all supported native V1 behavior: printer identity lookup, current counter, daily `PrinterLog`, `Printer_CartridgeInfo`, cartridge catalog/compatibility, and automatic `Ticket`/`Item_Ticket` operations.
- Use native GLPI REST V1 resources. Do not write directly to the GLPI database and do not add custom GLPI tables for telemetry.
- Manual single-printer synchronization, bulk synchronization and scheduled synchronization must use the same registered-printer synchronization service and the same V1 configuration snapshot. Preserve asset-identity verification, counter/history behavior, consumable mapping, catalog handling and result logging.
- Preserve backwards-compatible local settings migration where necessary: an older saved GLPI endpoint may be normalized to the V1 endpoint while retaining host and GLPI installation path. Never delete User Token/App-Token ciphertext or `storage/.application-key` during migration.
- Native GLPI PrinterLog charts must continue to receive native data. Do not add a GLPI plugin or modify GLPI core files to customize chart presentation.

## Asset identity and MAC/UUID fallback

- A valid Printer-MIB printer serial remains the primary asset identity for every make/model.
- Only when SNMP does not publish the printer serial may the application use a network MAC as an alternative. Prefer the standard IF-MIB `ifPhysAddress` plus MIB-II `ipAdEntIfIndex` or RFC 4293 `ipAddressIfIndex` join by `ifIndex`; vendor-specific interface MIBs (such as Zebra) may supplement it. Select the MAC only from exactly one interface whose published IP exactly matches the printer IP registered in this application. Never choose the first MAC, match by subnet, or use the configured IP itself as an asset key.
- The normalized MAC is matched against the existing native GLPI `Printer.uuid` field. Do not write or alter UUID automatically, and never substitute model, hostname, IP, vendor general unique ID, board serial or printhead serial as an asset key.
- Require exactly one search result and a second exact verification from the individual GLPI Printer read before any write. Missing, malformed, ambiguous, conflicting-source or mismatched identities fail closed.
- Implement and test this alternative identity through the native REST V1 search options. No plugin lookup route or alternate API transport is permitted.

## Current asset counter and PrinterLog semantics

- Prefer a unit-verified Printer-MIB cumulative marker for `Printer.last_pages_counter`. If absent, allow an explicit cumulative manufacturer metric already mapped to native `PrinterLog.total_pages`, then an explicit cumulative `PrinterLog.prints` metric. Mirror only one source value; never sum independent counters.
- Preserve the source metric in native `PrinterLog`: Zebra lifetime label counts remain `prints` and may be mirrored to the GLPI asset's current counter field as labels, not reclassified as pages. Do not infer B/W or color from a total, or use copy/scan/fax subcounters as the current total.
- Verify the current asset counter write/read-back through REST V1, with a second individual identity check, just as for all other writes.

## Manufacturer-specific label media

- A Brother QL label printer's status response is not a toner gauge. Use the documented Brother status OID only for media presence/type and documented error flags; never infer roll remaining, labels remaining or percentage unless a separate, explicitly documented and validated OID provides that quantity.
- Printer-MIB negative sentinels (`-1`, `-2`, `-3`) are semantic states, not quantities. A missing/negative level must never be given a percentage source (`reported` or `calculated`) or sent as a GLPI consumable percentage.
- Do not map a generic Brother `Thermal` row to toner/cartridge when its type/unit/level are unknown. Suppress it from the consumable pipeline only with a valid Brother label-status response and an exact, tested row signature; retain the ignored values/reason in diagnostics.
- Keep actual cumulative counter semantics unchanged. For Brother QL use the verified Printer-MIB marker unit/counter in `Printer.last_pages_counter` and `PrinterLog.total_pages` when the marker reports sheets; do not substitute roll/media state or fabricate a different metric.

## Required regression coverage

For every GLPI integration change, add or update REST V1 tests, covering as applicable:

- selected mode, endpoint and authentication transport;
- exact serial and generic MAC-to-UUID matching, standard/vendor interface IP-to-MAC joins, duplicate protections and individual asset verification;
- current counter fallback from PrinterLog metrics and daily `PrinterLog` create/update/read-back, preserving native metric semantics;
- consumable reads/writes and duplicate protections;
- catalog/model compatibility operations;
- scheduled and bulk entry points using the single V1 configuration;
- explicit failures for unavailable native V1 resources without alternate-API fallback.

A release must not be described as production-verified unless it has been exercised against a live GLPI installation with the intended API mode and permissions.


## Proprietary vendor MIB safety and metric semantics

- Vendor MIB extensions (HP, Samsung, Xerox, Lexmark, Zebra, Brother and others) must be gated by a verified enterprise OID or device identity and must have independent mocked regression coverage for supported and unsupported firmware responses.
- Query only documented read-only scalars/columns with SNMP GET/WALK. Never use SNMP SET; never query writable table columns, component-life reset objects, device configuration, job history, usernames, hostnames from jobs, document titles or other personal/business job metadata.
- Keep component life counters (drum, fuser, transfer roller, pickup rollers), scanner counts, alert codes and per-mode counters separate unless the MIB definition explicitly establishes an equivalent native GLPI metric. Never sum overlapping counters or infer total pages from simplex/duplex/color/scanner subcounts.
- Unsupported objects, `noSuchName`, unknown sentinels and timeouts remain unavailable. They must not be converted into zero, percentages, consumable models, or write payloads.
- Standard Printer-MIB remains the source of truth for page counter units and measurable consumables unless a tested vendor metric is explicitly selected as a fallback. New diagnostics must not alter GLPI writes or current-counter/PrinterLog semantics implicitly.
- Any new metric written to GLPI must be verified through REST V1, with read-back and exact serial/MAC identity checks across manual, bulk and scheduled execution.
