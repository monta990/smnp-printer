# HANDOFF — SMNP Printer 1.1.68

## Current handoff — 1.1.68

- Application version: 1.1.68. SQLite schema target is 15; migration 015 adds `snmp_profiles.itilcategories_id` with a zero default so existing SNMP profiles remain unchanged.
- Automatic consumable and unreachable-printer tickets inherit requester from `Printer.users_id`, assigned technician from `Printer.users_id_tech`, and location from `Printer.locations_id` on the individually re-verified GLPI Printer asset.
- Each SNMP profile can specify an ITIL category ID. A positive configured ID is written to `Ticket.itilcategories_id`; zero leaves GLPI's default category unchanged.
- Ticket actors use GLPI REST V1's native `_users_id_requester` and `_users_id_assign` input fields. Missing asset actors/location are omitted rather than replaced with the API integration user or local location.
- Shared prefill logic is used by both ticket flows and covered by `glpi-ticket-prefill-test.php`. Configure a category that exists and is available within the Printer asset's entity.
- The consumable path resolves profile category, ticket actors/location and encodes the complete JSON request before persisting `creating`; a local preparation exception leaves the prior alert state retryable, while the marker remains before the network POST.
- A pending recovery that falls back below the activation threshold now reaches the ordinary previous-ticket status check. An open ticket is reused; a terminal ticket is cleared before a new low episode creates its own ticket.
- A recovery follow-up only counts as present when it is public (`is_private=0`) and its stable episode reference is found. Follow-up lookup honors GLPI `range` pagination.
- Settings permissions guidance lists ITILFollowup read/create. README documents separate PHP CLI configurations for native-SNMP and mocked-SNMP suites, and packaged maintenance links point to repository documents.
- Before SMNP Printer closes an open consumable-recovery ticket, it adds a public ITILFollowup with the printer, installed consumable name and current SNMP percentage/meaning, then verifies that entry in the ticket timeline. Only after this verification does it send the close PUT.
- If the note cannot be stored and verified, the ticket stays open and the state recovered_ticket_followup_pending retries. A stable episode reference avoids duplicates if GLPI committed the POST but the response was lost.
- Already-closed historical tickets are not backfilled or otherwise changed. The GLPI API account needs ITILFollowup read and create permissions in addition to Ticket and Item_Ticket.
- Adoption of an unbound historical ticket is read-only: it requires an already-existing exact Item_Ticket relation to the currently mapped Printer. No relation is created when the original GLPI asset cannot be proven; the row remains unbound and visibly pending.
- Persisted recovered-ticket closure/link pending states retry while the current reading remains above the alert trigger, including the hysteresis band below the recovery threshold. When the reading falls back to or below the trigger, the normal low-alert path takes over.
- The ticket is re-read immediately before the close PUT, so an operator status change already saved before that read is respected. GET plus PUT is not atomic; a technician update after the final GET can still race with the close and must be verified in GLPI's ticket history.
- The activation threshold is restricted to 1–99%; recovery accepts 1–100% and must be strictly greater than activation. A 99% trigger may use 100% recovery.
- Historical rows already marked is_low=0 / status=recovered are reconciled on the next normal sync when the live reading meets the configured recovery threshold. An existing open ticket is closed only after its current Ticket state and exact Item_Ticket association to the mapped GLPI Printer are verified.
- Deployment warning: before upgrading, pause the scheduled GLPI synchronization or disable consumable alerts in GLPI settings. Review historical tickets that may be closed by recovery on the first qualifying sync, then resume the selected automation. The per-printer ticket-creation switch does not disable recovery closure. This includes tickets an operator intentionally left open or reopened before this release; the old local recovered state cannot preserve that intent.
- For an older row with no saved GLPI asset binding, a cached `glpi_ticket_linked` flag is not ownership evidence: adoption and closure require GLPI to prove the exact existing Item_Ticket relation to the current Printer. The application does not create a retroactive relation when the original asset is unknown; it leaves the episode pending for manual review. When the saved original asset binding exists and matches the current Printer, a missing relation can be created and verified before closure. A confirmed absent relation for an unbound row remains a manual-review warning and does not count as a technical sync failure; transport and permission/read errors still count.
- If an unbound legacy ticket is already solved or closed while the consumable remains low, the old ticket reference is cleared but the local low episode remains active. No replacement ticket is created until recovery is reached and a new low episode begins.
- The real Canon imageFORCE 1643/P case (T06 Black, 99% remaining, GLPI ticket #1597, Printer #7) is covered by regression tests.
- Both alert thresholds are configurable in Configuración → GLPI. Defaults remain 15% activation and 25% recovery; activation accepts 1–99%, recovery accepts 1–100% and must be greater than activation. Older configurations derive the previous default hysteresis until the setting is saved.
- Once a close is read-back verified, later healthy syncs do not issue another PUT. A technician reopening a ticket after that verified closure is respected; the application does not close it again for the same recovered episode.
- GLPI status 5 is recorded as solved (recovered_ticket_solved); status 6 is recorded as closed (recovered_ticket_closed). A transport exception or non-success PUT is reconciled with a GET before being recorded as pending.
- recovered_link_pending and recovered_ticket_close_pending are visible warnings and are retried on the next normal synchronization. Failed telemetry is not rolled back by the ticket workflow.
- Regression coverage includes retroactive close of the supplied historical case, unbound-ticket safety, manual ticket reopen, GLPI asset remapping, rejected PUT retry, successful PUT with non-6 read-back, ambiguous PUT after remote commit, custom trigger/recovery thresholds and status-5 versus status-6 handling.
- GitHub Actions must pass on the updated PR before deployment. A live GLPI permission/behavior check remains a deployment validation item.

## Previous handoff — 1.1.62

- Application version: 1.1.62. SQLite schema target remains 14; no migration is required.
- When an automatic consumable alert is recovered above the configured hysteresis, the application closes only the GLPI Ticket ID stored for that local printer/consumable alert episode.
- Before closing, it reads the ticket and confirms the ticket's exact Item_Ticket relation to the mapped native GLPI Printer asset. It then sends REST V1 PUT Ticket/{id} with status=6 and confirms the closed state using a final GET.
- Already solved/closed tickets are left unchanged. Unavailable tickets, unverified links, rejected updates and failed read-backs remain visible as pending/error results; telemetry synchronization is not rolled back.
- The automatic closure is not triggered by a healthy reading without an associated alert ticket, nor does it affect manually created or unrelated tickets.
- Regression coverage includes close-on-recovery, final state verification and idempotency on repeated healthy syncs. GitHub Actions must pass before deployment.



## Current handoff — 1.1.60

- Application version: 1.1.60. SQLite schema target: 13. Migration 012 adds local physical-printer identity-cycle state; migration 013 binds the cycle to the exact GLPI Printer asset, persists corroborating serial/MAC evidence, and makes reset recovery resumable and asset-specific.
- When a verified printer serial/MAC identity changes, the detection day is kept as the previous physical printer's final GLPI daily history point. The current counter and PrinterLog are not overwritten on that day.
- Starting on the next GLPI calendar day, a one-time authorized reset writes the new device's published cumulative counters, including lower total/B/W/color/scan/print/copy values. The reset is committed only after the current counter and daily PrinterLog are read back and verified. Monotonic protection resumes afterward.
- Successful prior glpi_sync_runs are used to bootstrap identity state during upgrade without a fixed 100-row cutoff, including a new serial already seen by the previous build on the day of replacement. A MAC fallback corroborated by the same verified MAC is treated as the same physical printer, not as a replacement.
- All Printer-MIB class-4 supplies are interpreted according to RFC 3805: a class-4 row is a receptacle, and prtMarkerSuppliesLevel reports the free space remaining in that receptacle. The rule is manufacturer/model independent; no Canon-specific exception is used.
- Class-4 supplies are classified as **Receptáculo (espacio libre)** in the operator diagnostics. The displayed `100% · SNMP` is the measured free space remaining, so 100% means available capacity, not a full bin. The configured threshold (15% by default) triggers at or below that remaining-space value; recovery uses the configured hysteresis. A false alert episode created by older fill-percentage logic is rearmed on the next sync once the free-space reading crosses the recovery level. Existing GLPI tickets are not deleted or automatically closed.
- GLPI integration remains native REST API V1 only. No GLPI plugin is bundled or required.
- Ticket-to-printer Item_Ticket relations are now read before POST and verified after POST through the native Ticket child collection. Retries detect an already-existing exact relation and do not create duplicate associations. Recovery of an older alert also rechecks and repairs a missing relation that an earlier build may have marked linked without read-back.
- Regression coverage includes physical identity cycles, serial-to-MAC continuity, more than 100 history rows during bootstrap, missing-GLPI-date write suppression, schema migration 013, class-4 semantics across manufacturers, threshold/hysteresis behavior, recovery of a legacy false alert and verified/idempotent ticket associations. GitHub Actions must complete on the pull request before deployment.

## Deployment notes for 1.1.60

1. Back up the full existing storage directory, especially printers.sqlite and .application-key.
2. Deploy over the existing application directory without replacing the storage directory.
3. Open the application once so migrations 012 and 013 are applied automatically.
4. Verify one replacement scenario: the detection-day row stays unchanged; the following GLPI day creates the new lower counter point and updates last_pages_counter.
5. For any class-4 receptacle, verify that the diagnostic displays **Receptáculo (espacio libre)** and the measured percentage as `100% · SNMP`: 100% must not trigger an alert, while 15% remaining must trigger one at the default threshold. Close the already-created false ticket manually if it is still open.


## Release

- Product name: **SMNP Printer** (SNMP remains the technical protocol acronym).
- Application version: **1.1.55**.
- Local SQLite schema target: **11**; migration 011 adds only local state for unreachable-printer ticket alerts.
- GLPI integration: **native REST API V1 only** (`/api.php/v1` or `/apirest.php`, according to the route enabled on the server).
- No GLPI plugin is bundled or required. The former `glpi-plugin/smnpprinterapi` directory and all V3/OAuth2 transport code have been removed.
- SNMP v1, v2c and v3 remain supported; SNMPv3 is the printer-management protocol and is unrelated to GLPI API V3.
- Windows Server / IIS remains the deployment target; PHP application and JavaScript remain dependency-free.

## Changes in 1.1.55 — unreachable-printer incident tickets and settings UI

- Added an opt-in GLPI REST V1 incident alert after a configurable number of consecutive no-response SNMP syncs (default: 3; range: 1–20). The setting defaults to disabled.
- The GLPI Printer ID is obtained only from a successful earlier mapping, or from the alert-state row persisted after that mapping was verified. Before `POST /Ticket/`, the app reads `/Printer/{id}` to verify that the native asset still exists. It then creates the incident and associates the asset through `POST /Item_Ticket/`. No orphan ticket is created when there is no verified asset mapping.
- Migration `011_glpi_unreachable_alerts.php` stores per-printer consecutive failures, GLPI asset ID and ticket state. If Ticket creation returns an ambiguous result, the app will not blindly repeat the POST; if only Item_Ticket linking fails, later syncs retry the relation without creating another ticket. A recovered SNMP response resets the failure counter but never closes the GLPI ticket.
- The app cannot tell whether missing SNMP responses are caused by power loss, routing/firewall/UDP 161, packet loss, a timeout or invalid SNMP credentials. The setting page warns the operator to verify the SNMP profile.
- Settings form checkboxes were normalized to fixed native dimensions/alignment. Connection status now distinguishes missing configuration, untested and last test result. Saving integration settings invalidates older connection diagnostics until a new test is run, using a diagnostic-ID baseline instead of timestamp precision. SNMP community state is labeled `Falta configurar` instead of the ambiguous `Pendiente`. The UI no longer mentions a specific GLPI release number.
- No GLPI plugin is included or required. Native Printer/PrinterLog/Printer_CartridgeInfo/Ticket/Item_Ticket objects remain the only GLPI data plane.

## Changes in 1.1.54 — GLPI V1-only simplification

- Removed High-Level API V3 selection, OAuth2 token handling, V3 diagnostics, compatibility adapter, and `PrinterTelemetry` request mappings.
- Removed the companion GLPI plugin package. SMNP Printer now communicates with GLPI using only native REST V1 resources.
- Preserved V1 synchronization for `Printer.last_pages_counter`, daily `PrinterLog`, `Printer_CartridgeInfo`, toner catalog/compatibility, and automatic `Ticket` plus `Item_Ticket` associations.
- Preserved native GLPI PrinterLog history and built-in chart UI. The former plugin-injected chart grouping control is not included; its removal does not delete or rewrite any GLPI chart or history data.
- Added safe settings migration on application startup: prefer an existing V1 endpoint; otherwise derive `/api.php/v1` from an older shared/V3 endpoint without changing host or GLPI installation path. Preserve V1 token ciphertext and all SNMP secrets. Delete only obsolete GLPI OAuth/V3 setting keys. `storage/.application-key` is never regenerated or deleted by this migration.
- No SQLite schema migration. The historical `glpi_bulk_sync_runs.api_mode` column remains to preserve existing run history; new executions are recorded as `legacy_v1`.

## Deployment and upgrade

1. Back up `storage/printers.sqlite` and `storage/.application-key` before replacing application files. Preserve the existing `storage` directory; never replace it with an empty ZIP copy.
2. Deploy the 1.1.55 application files over the existing SMNP Printer installation. There is no GLPI plugin folder to deploy.
3. Open the application and verify **Configuración → GLPI** shows the single REST V1 endpoint and that the existing User Token remains configured. If the prior installation only had V3/OAuth credentials and no V1 User Token, configure a valid V1 User Token before syncing.
4. Run the GLPI connection diagnostic, then test one non-critical printer. Verify its current counter, native `PrinterLog` row and consumables. For unreachable-printer tickets, first complete one successful GLPI sync for that printer; then enable the option and test with a lab device or a controlled temporary network block. The feature is off by default.
5. Open the printer in GLPI and confirm its native Contadores chart and existing historical points remain available.
6. After the V1 connection and one-printer sync succeed, uninstall **SMNP Printer API** from GLPI's plugin manager. Its `plugin_smnpprinterapi_uninstall()` hook is non-destructive: it owns no tables and does not delete native printers, `PrinterLog`, consumables or catalog records. GLPI leaves plugin files on disk, so remove `<GLPI_ROOT>/plugins/smnpprinterapi` manually after uninstalling.

## Validation caveat

This package must be considered locally validated only. It has not been written against the live production GLPI server as part of this release. See `VALIDATION.md` for exact commands, pass counts and skipped checks. The previously installed companion plugin must be uninstalled from GLPI after V1 is verified; the new application ZIP intentionally does not attempt remote plugin removal.

---

## Changes in 1.1.53 — automatic GLPI consumable tickets

- The optional feature defaults to disabled. Settings are stored as `glpi_consumable_alerts_enabled` (`0` by default), `glpi_consumable_alert_threshold` (`15` by default) and `glpi_consumable_alert_urgency` (`3`, normal urgency). Threshold is validated from 1 through 100.
- Alert evaluation runs on the existing manual, bulk and scheduled syncs; it does not add an independent SNMP polling worker. Manual, bulk and scheduled syncs all execute through `app_sync_registered_printer()`. It passes the PDO connection and local printer metadata to `app_sync_glpi_printer()`, which calls `app_glpi_process_consumable_alerts()` using the already authenticated REST V1 session, headers and transport.
- REST V1 creates a native demand/request (`type=2`) using `POST /Ticket/`, then associates the existing printer through `POST /Item_Ticket/` with `tickets_id`, `itemtype=Printer`, and the GLPI `items_id`. The ticket inherits `entities_id` from the GLPI Printer item when available and includes the printer identity, serial, IP/location, consumable label, SNMP percentage, threshold and detection timestamp.
- Required GLPI V1 permissions: create and read Ticket, create Item_Ticket relationships, and read the Printer item. The app itself does not change GLPI core files or write to GLPI's database.
- This restriction is superseded in 1.1.54: the application now uses REST V1 exclusively and ticket creation/asset association are enabled through native `Ticket` and `Item_Ticket` resources.
- SQLite migration `010_glpi_consumable_alerts.php` creates local table `glpi_consumable_alert_state`, unique by local `printer_id` and stable SNMP supply index/type. A low-level episode is recorded before the external ticket POST so process termination cannot blindly create duplicates. Definitive GLPI 4xx rejections except 408 rearm the state for retry on the next normal sync; network/5xx/408 or responses without a verifiable ID are not retried automatically because GLPI may have committed the ticket despite an ambiguous response.
- Repeated polls in one episode never create another Ticket. If the ticket was created but Item_Ticket failed, later polls retry only the relation. When a recovered consumable falls again, an open/unknown previous ticket is reused conservatively; a solved (`5`) or closed (`6`) ticket permits a new ticket. Recovery never closes the GLPI ticket.
- Hysteresis rearms ordinary remaining-life supplies at `max(threshold + 10, 25)` (capped at 100). The Printer-MIB `prtMarkerSuppliesClass=4` value (`receptacleThatIsFilled`) represents a filled receptacle, so its trigger is inverted (85% full at default 15% remaining-life configuration) and it rearms at the inverse recovery level.
- Alert errors are surfaced as warning/partial sync results without rolling back successful telemetry changes. The companion plugin has been removed in 1.1.54; no GLPI plugin is required.
- Deployment: back up and preserve the existing `storage/printers.sqlite` and `storage/.application-key`; bootstrap automatically applies migration 010. Do not overwrite the production `storage` folder with the ZIP copy.
- Regression suite: `tests/glpi-consumable-alerts-test.php` covers native Ticket and Item_Ticket payloads, duplicate suppression, association retry, rearm, reusing active tickets, opening a new ticket after a terminal ticket, filled-receptacle threshold and no V3 writes.


## Changes in 1.1.52 — grouped native GLPI PrinterLog chart

- Added a page-scoped companion-plugin UI layer that filters the native GLPI PrinterLog ECharts series into **Resumen** (total pages, prints, copies), **Desglose B/N y color**, **Escaneos**, and **Otros**. Controls are localized for English and Spanish GLPI interfaces and recognize B/N as well as B/W labels.
- **Resumen** is selected by default; the user can switch views without losing any native PrinterLog values.
- The filter only changes ECharts legend visibility. All GLPI PrinterLog fields continue to be stored and remain available to API reads, GLPI exports and comparisons. No counter is discarded, summed, rewritten or migrated.
- Plugin JavaScript/CSS hooks are loaded only on `front/printer.form.php`; GLPI core files remain untouched.
- Companion plugin is `smnpprinterapi` 1.0.7. SQLite schema remains 9.

## Changes in 1.1.51 — Canon counter interpretation

- Corrected Canon C55xx mapping to the published Counter Check indexes: 101 Total 1, 201 Copy Total 1, 301 Print Total 1, and 501 Scan Total 1. In the user's Canon imageFORCE 520/P example, the raw readings 560/98/462/41 now map to total pages/copies/prints/scans respectively; 560 is no longer misreported as copies.
- Mapped indexes 112/113 to B/W page-size buckets and 122/123 to full/single-colour page-size buckets. These no longer populate copy fields.
- Canon diagnostics now query and show both C55xx and LPB tables when available, so data-source selection can be checked directly.
- Added focused regression coverage for the user's observed values, Canon page-size subgroups, and LPB complement behavior.
- Added one-time reclassification for an existing current/latest Canon PrinterLog row only when `copies` exactly duplicated `total_pages` under the old mapping and the new C55xx OID 101/201 values prove the correct split. V1 applies the guard directly; V3 passes a correction marker that plugin 1.0.6 independently validates against the GLPI printer's stored Canon manufacturer. Other counter regressions remain blocked.
- No SQLite migration; schema remains 9. Companion plugin is `smnpprinterapi` 1.0.6. REST V1/V3 route names and native fields are unchanged.

## Changes in 1.1.50 — GLPI V3 permissions and printer lookup diagnostics

- Companion plugin upgraded to 1.0.5. `/PrinterTelemetry/Status` now reports effective OAuth-user rights for `Printer READ/UPDATE`, `CartridgeItem READ/CREATE/UPDATE`, `Manufacturer READ/CREATE`, `PrinterModel READ` and `CartridgeItemType READ/CREATE`.
- Printer lookup returns HTTP 403 with `required_permission=Printer: READ` when global printer read is absent; it separately reports candidates excluded by item/entity-level READ restrictions.
- `searchPrinters()` catches PHP `Throwable`, logs it through GLPI `ErrorHandler` with a diagnostic ID and returns safe JSON containing operation, stage, exception class and redacted message.
- App diagnostics require `Printer READ` and `Printer UPDATE` before V3 sync, surface optional catalog rights and distinguish HTTP 500 internal exceptions from HTTP 403 permission denials. Catalog CREATE rights are optional and only needed when automatic catalog creation is enabled.
- Raw response diagnostics now include body length, sanitized preview, JSON parse error and request/correlation ID where present. No credentials or query serial/UUID values are logged.
- Permission matrix: mandatory `Printer READ` and `Printer UPDATE`; optional catalog `CartridgeItem READ/UPDATE`, `Manufacturer READ`, `PrinterModel READ` and `CartridgeItemType READ`; CREATE rights are only required when auto-creation of catalog models/manufacturers/types is enabled. The plugin returns structured 403 errors for these missing permissions and logs internal exceptions with a diagnostic ID.
- No SQLite migration; schema remains 9. V1 behavior is unchanged.

## Changes in 1.1.49 — correct body-less V3 request headers and diagnostics

- Root cause reproduced from the production diagnostic: `/PrinterTelemetry/Status` in the real synchronization path was requested as GET with `Content-Type: application/json` because the shared V3 header set was reused for all methods. The read-only connection diagnostic did not send that header, which is why the test button succeeded while synchronization returned `Cuerpo JSON no válido` and incorrectly claimed the extension was missing.
- Added `app_glpi_v3_request_headers()`; it strips Content-Type for body-less GET/HEAD/DELETE/OPTIONS and preserves/adds JSON Content-Type for POST/PUT/PATCH with a body.
- The status probe now uses normalized GET headers; all translated compatibility requests normalize headers before the transport.
- Added request diagnostics to V3 response objects without retaining Authorization values: method, path without query, request Content-Type, body bytes, Authorization scheme, HTTP status, response Content-Type, Server and decoded JSON keys.
- `app_glpi_safe_message()` includes these safe fields for V3 errors. `app_glpi_v3_extension_status_failure()` distinguishes invalid JSON-body request errors, 401/403 auth/permission failures, and 404/501 missing/unregistered route cases.
- Regression tests confirm actual sync GET `/PrinterTelemetry/Status` contains no Content-Type, no body-less V3 extension GET carries it, JSON writes retain it, and Bearer authorization is preserved.
- Test runtime: PHP 8.4.24. `glpi-printer-sync-test.php` passes 301 assertions; SQLite history assertion is skipped because `PDO_SQLite` is unavailable. No live production write was performed.

## Changes in 1.1.48 — independent REST V1 and High-Level API V3 PrinterLog regression

- Audited the current synchronization flow. Both modes call the same `app_glpi_read_session_date()` and `app_glpi_sync_printer_log()` logic after establishing their own API transport and authenticated headers.
- REST V1 calls `GET {legacy_api_base}/getFullSession` using `Session-Token` and optional `App-Token`; the V1 native PrinterLog collection/create/update/read-back calls continue over `/Printer/{id}/PrinterLog/` and `/PrinterLog/`.
- High-Level API V3 calls the shared legacy-shaped `getFullSession` request through `app_glpi_v3_compat_request()`, which maps it to `GET /PrinterTelemetry/Session` with OAuth Bearer. PrinterLog operations map to the companion extension's PrinterLogs endpoints.
- Added full integration tests: V1 initial sync creates/verifies PrinterLog; V1 first session-date request returning 503 is retried and then successfully creates/verifies the point; V1 permanent 403 is reported as a date failure and blocks history writes; V3 first Session request returning 503 is retried and then successfully creates/verifies the point.
- Fixed an observability defect: after successful date retrieval, `app_glpi_sync_printer_log()` replaced the earlier result array, discarding `date_attempts` and `session_http_status`. These are now preserved on the final per-printer result, with the API-specific session endpoint recorded.
- No local date fallback is used. Transient HTTP/network errors and successful-but-incomplete session responses receive bounded retries; permanent 4xx errors are not retried.
- This validates the transport and shared engine through simulated HTTP responses; it does not prove that the production legacy V1 user's GLPI permissions or hosting route are correct. A real V1 run must show `getFullSession` HTTP 2xx followed by PrinterLog GET/POST-or-PUT/GET verification.
- Manual, global and scheduled entry points share the same synchronization service. No SQLite migration; schema remains 9. Companion plugin remains `smnpprinterapi` 1.0.6.

## Changes in 1.1.47 — daily PrinterLog and Canon counter fallback

- Added `app_glpi_read_session_date()` with bounded retries. It calls the shared authenticated `getFullSession` request; in V3 the compatibility adapter routes it to `PrinterTelemetry/Session`. Transient HTTP/network errors and successful responses without a valid session date are retried up to three attempts.
- No local clock fallback was added. If all attempts fail, `printer_log.status=glpi_date_unavailable` includes attempts, HTTP status and safe response detail; no incorrectly dated row is written.
- Canon C55xx and LPB data are now treated as complementary counter sources. C55xx retains priority; LPB fills only missing metrics, notably `total_pages` when C55xx lacks the grand total.
- Added regression assertions for transient session retry, invalid session clock handling and overlapping Canon C55xx+LPB tables.
- Manual, bulk and scheduled triggers still call the exact same shared runner. No trigger-specific PrinterLog suppression exists in the code path.
- No SQLite migration; schema remains 9. Plugin `smnpprinterapi` remains version 1.0.6.

## Changes in 1.1.46 — final technical plugin key

- Finalized the companion plugin technical key and folder as `smnpprinterapi` before the first production installation.
- Renamed all GLPI callbacks, constants, hook registry keys, controller class/file, Marketplace XML/artwork names, package paths and diagnostics to the same key.
- Bumped the companion plugin version from 1.0.3 to 1.0.4 and application version from 1.1.45 to 1.1.46.
- No compatibility alias or database migration is needed because the former key was never installed in production. If an experimental `printeripmanagerapi` code folder exists, disable and remove that folder before installing `plugins/smnpprinterapi`; the bridge owns no data tables.
- The API route family remains `/PrinterTelemetry`; V1 and V3 transports and payload contracts are unchanged.

## Changes in 1.1.45 — GLPI plugin lifecycle and marketplace package

- Added `hook.php` with explicit no-op install/uninstall callbacks because the bridge owns no database tables or configuration.
- Corrected author metadata to Edwin Elias Alvarez and included the local 256 × 256 `logo.png`, catalog image and XML manifest.
- Built the first standalone plugin package under the pre-production key; it is superseded by the final 1.0.4 `smnpprinterapi` package.

## Changes in 1.1.44 — shared-host OAuth2 Basic client authentication

- Changed both the GLPI V3 connection diagnostic and production synchronization token request to OAuth2 `client_secret_basic`.
- The token request sends `Authorization: Basic base64(client_id:client_secret)`. The form body carries only `grant_type=password`, technical username/password and `scope=api`; Client ID and Client Secret are not duplicated in the body.
- Subsequent protected V3 calls continue to use the returned Bearer token. REST V1 behavior is unchanged.
- This is an application-side workaround for shared Apache/PHP-FPM hosting that may inject an empty Authorization variable. GLPI 12's HL API router explicitly skips pre-route Bearer validation for a Basic authorization header, allowing `/api.php/token` to reach the OAuth grant controller.
- Diagnostics state that Basic client authentication was used without displaying its value. Error sanitization now redacts Basic, Bearer and legacy user-token Authorization values.
- Regression tests verify Basic header generation, absence of duplicated client credentials in the form body, continued Bearer use for protected routes, unchanged V1 behavior, and non-disclosure of raw/encoded secrets.

## Technical implementation — OAuth V3 client authentication

Files changed in 1.1.44:
- `app/integrations.php`: shared helpers build the Basic client-authentication header and password-grant form body; both V3 token request paths use them. The safe error renderer redacts Basic values and classifies persistent `Missing Bearer` as likely Basic-header stripping or empty-header injection by the host.
- `tests/glpi-api-modes-test.php`: verifies diagnostic token request uses Basic, omits duplicate `client_id`/`client_secret` from body, and redacts secrets from failure diagnostics.
- `tests/glpi-printer-sync-test.php`: verifies real synchronization token request uses Basic and subsequent API calls continue to use Bearer.
- `app/bootstrap.php`, `README.md`, `CHANGELOG.md`, `HANDOFF.md`, `VALIDATION.md`: release metadata/documentation updated to 1.1.44.

Security and compatibility:
- Client ID/Secret are never added to the encoded form body when Basic authentication is used.
- No Authorization value is displayed or persisted in synchronization/diagnostic logs.
- User name/password remain in the OAuth Password Grant form body, sent only over the configured HTTPS endpoint with TLS peer and hostname verification enabled.
- No SQLite migration, GLPI V1 change, SNMP change, Cartridge tab payload change, or companion plugin update. Schema remains 9; `smnpprinterapi` remains 1.0.2.
- If the shared host strips or replaces even an incoming Basic header, the remaining server-side workaround is to adjust `src/Glpi/Api/HL/Router.php` so `handleAuth()` treats an empty/whitespace Authorization value as absent. Any core patch must be backed up and reapplied after GLPI updates; non-empty Bearer headers must continue to be validated normally.

## Changes in 1.1.42 — authoritative vendor identity

- Fixed false Sharp detection for Lexmark MX-series devices. The actual Lexmark MX522adhe identity (`1.3.6.1.4.1.641.52.71107184`) matched Sharp only because the old fallback considered `MX` plus digits sufficient.
- `app_snmp_vendor_matches()` now treats known manufacturer enterprise OIDs as authoritative and refuses a different vendor's name/model fallback when one is present. The known list covers the supported enterprise roots, including legacy Konica/Minolta roots.
- Removed the generic Sharp `MX` heuristic; explicit Sharp wording or the Sharp 2385 enterprise OID is required.
- Added exact regression tests for the supplied Lexmark device, conflicting text, zero Sharp GET/WALK requests, genuine Sharp activation and ambiguous generic `MX` model names.
- Corrected strict type handling for numeric enterprise keys in `app_snmp_vendor_name()`.
- No schema/API/GLPI plugin changes. Schema remains 9; companion plugin remains 1.0.2.

## Changes in 1.1.41 — complete GLPI Cartridge-tab data mapping

- Expanded the shared V1/V3 sync preparation to send useful standard Printer-MIB rows and manufacturer consumable details to `Printer_CartridgeInfo`, the table displayed in the printer's **Cartridges** tab.
- Standard rows include valid percentages, quantities with explicit units, native color/type tags, max/used/remaining values when the supply is class 3 and level/max use the same known impression/sheet unit, plus descriptive text for meaningful generic supply descriptions.
- Corrected IANA Printer-MIB supply-type semantics; waste ink/wax, ink ribbon, fuser oil, corona wire, oil wick and fuser oiler remain independent descriptive records rather than being mislabeled as toner waste/maintenance kits.
- Added HP remaining-life handling using HP-specific unit enums 1/2, textual raw state code, estimated yield, pages printed on supply and kilo-pixels; unknown HP units/sentinels are not interpreted as percentages. Added Brother textual toner states and remaining pages; Pantum toner/drum values, models/yield/current-toner usage; OKI current/max toner and drum/belt/fuser values; Xerox supply metadata; Samsung component life counters.
- Standard Printer-MIB properties have priority over vendor-specific values. A numeric value is treated as percentage only when the MIB identifies percent or a valid level/max ratio exists. Text quantity values avoid the literal `pages` where they do not mean pages remaining, matching GLPI's Cartridge tab renderer.
- The integration updates only `Printer_CartridgeInfo`. It does not use physical `Cartridge` items, does not change stock, does not create or install cartridge units and does not alter the printer asset identity.
- Added end-to-end simulated read/write/read-back tests for Brother text statuses and expanded supply mappings. No SQLite migration; schema remains 9 and companion plugin remains 1.0.2. All changes are in the shared path for REST V1 and High-Level API V3.

## Changes in 1.1.40 — expanded manufacturer private-MIB diagnostics and full-width UI

- Added read-only private diagnostics for Canon C55xx/LPB counter tables; Kyocera general identity/capabilities; Ricoh engine counters, scanner states and EngineCounterTable; Konica Minolta 18334 counters; Brother status/toner/function counters; and Pantum global/toner/drum telemetry.
- Konica Minolta detection now recognizes 18334, legacy Konica 2364 and legacy Minolta 2590. Modern 18334 counter OIDs are not queried for legacy identities unless model text confirms the modern family.
- Corrected Konica copy/print counter OIDs and removed the unverified `originals` to `scanned` mapping. Pantum's global lifetime counter is a fallback only when standard total pages are absent; current-toner pages and undocumented table indexes are never converted to lifetime/duplex/copy/print totals.
- Added generic expandable diagnostic panels and a 43-assertion vendor-expansion test. All new private collectors use SNMP GET/WALK only; they do not query write-capable objects, reset objects, jobs, users or document names.
- Expanded the application shell to the viewport width and the SNMP diagnostic modal to 96vw with responsive padding.
- No SQLite migration: schema remains 9. GLPI V1/V3 adapters and the companion `smnpprinterapi` 1.0.2 are unchanged.
- Validation uses simulated SNMP and GLPI responses only. Model/firmware availability and Windows Server/IIS presentation still require a live environment check.

## Changes in 1.1.39 — HP, Samsung and Xerox proprietary MIB diagnostics

- Added read-only `HP-LASERJET-COMMON-MIB` queries for status display/source/paper, read-only status flags, printed-media/mode tables, scanner/ADF/flatbed and accessory counters, and read-only consumable-life/yield/pages-on-supply fields.
- Added read-only `SAMSUNG-PRINTER-EXT-MIB` queries for drum/transfer/fuser/roller life objects and read-only `scmPrtCountTable` columns. Resolution (column 7) and component-life reset objects are intentionally excluded.
- Added read-only `XEROX-HOST-RESOURCES-EXT-MIB` / `XEROX-PRINTER-EXT-MIB` queries for Printer-MIB group support, XStatus/conditions, consumables metadata and alert fields. Alert RowStatus and writable supply-detail columns are excluded.
- Added expandable diagnostic sections in the SNMP modal for HP, Samsung and Xerox, including returned OIDs/values, table indices, unsupported-object errors and interpretation notes.
- Vendor-specific readings are diagnostic-only except for existing safe HP page-counter mappings already used by `app_snmp_collect_page_counters`; no counter from a component life table or scanner subcounter is added to total pages, and no private metric is fabricated as a PrinterLog field.
- No SNMP SET, reset, writable objects, jobs/users/document titles, or work-history tables are queried. No SQLite migration (schema 9), companion plugin update, GLPI V1/V3 transport change or live-production claim.
- Added `tests/snmp-vendor-mibs-test.php` (41 assertions). Validation is simulated SNMP; live vendor firmware support remains to be confirmed per model.

## Changes in 1.1.38 — Lexmark Private MIB and modal copy

- Added read-only GET/WALK support for documented `LEXMARK-PVT-MIB` objects on devices identified under enterprise OID `1.3.6.1.4.1.641`: `pgTotal`, `pgMono`, `pgColor`; `prtgenInfoTable`; `prtgenStatusTable`; and read-only adapter/interface metadata.
- Standard Printer-MIB remains the primary source for current `Printer.last_pages_counter` and consumable rows. Lexmark private `pgTotal` fills the total only if standard total is unavailable; `pgMono` and `pgColor` are additional independent cumulative metrics when the model publishes them.
- Removed unverified/private OID assumptions for copy/fax/scan counters and alerts. No job-history/current-job table or user/job metadata is collected. The Lexmark adapter never issues SNMP SET. Unsupported or `unknown` values stay unavailable and are omitted from history.
- The MX522adhe diagnostic supplied by the user already exposes standard Printer-MIB counter 102061 and three quantifiable supplies: imaging unit (19%), black cartridge (29%) and maintenance kit (46%). Those standard rows remain authoritative; private-MIB readings are additive only when available. This observation is user-provided and not a new live test by this release.
- Fixed diagnostic modal and bulk-result copy handlers so the copy operation starts before disabling the clicked control. HTTPS uses Clipboard API; an asynchronous rejection presents the complete selected payload plus a retry button requiring a fresh click inside the dialog. HTTP/no-Clipboard environments use synchronous `execCommand` fallback. No false-success state is shown.
- Added/updated Lexmark private-MIB tests, V1/V3 synchronization regressions and modal/bulk copy event-order assertions.
- No SQLite migration; schema target remains 9. Companion GLPI plugin remains SMNP Printer API 1.0.2 and does not need an update.
- Validation used simulated SNMP and GLPI transports. The two MX522adhe units were not polled live from this build, and the copy flow was not exercised in the production Windows Server/IIS browser.

## Changes in 1.1.37 — Brother QL label media status

- Uses Brother's documented status OID `1.3.6.1.4.1.2435.3.3.9.1.6.1.0` and decodes a validated 32-byte response. QL-810W model code, loaded-media type/presence, status type and documented error flags are included in the SNMP diagnostic. The response is displayed read-only; it does not write any new GLPI asset field.
- Filters the specific Brother QL Printer-MIB placeholder row only when a valid Brother status block exists and the row matches description `Thermal`, class `1`, type `2`, unit `2`, level `-2`. The excluded row remains explained in the diagnostic and is never sent as a toner/cartridge percentage.
- Percentage-method classification now requires a non-negative numeric level; unknown Printer-MIB sentinels cannot report a calculation source.
- The existing counter flow is preserved for both API adapters. The sample QL-810W current counter remains `12414` in `Printer.last_pages_counter`, and the daily history remains `PrinterLog.total_pages=12414`.
- No database migration and no companion plugin change. Schema target 9; plugin 1.0.2.

## Changes in 1.1.36 — product rename

- Updated all application-facing branding, browser titles, UI monograms, diagnostic/copy report headings, logs and documentation to **SMNP Printer**.
- Renamed the scheduled task to `SMNP Printer - GLPI Auto Sync`; re-run `scripts/install-glpi-auto-sync-task.ps1` once as administrator to replace the old display name. The uninstaller recognizes both old and new task names.
- New OpenSSL secret writes use the new AES-GCM associated-data context; decryption falls back to the legacy context for existing ciphertext. Keep `storage/.application-key` unchanged.
- No SQLite schema change or GLPI data change.

## Changes in 1.1.35 — cumulative counter on asset and common interface discovery

- The selected current asset counter now follows a strict priority: unit-verified Printer-MIB marker, explicit cumulative manufacturer `PrinterLog.total_pages`, then explicit cumulative `PrinterLog.prints`. The selected integer is written/read back in native `Printer.last_pages_counter` in both V1 and V3.
- The native history property remains unchanged. For Zebra ZT label printers, the odometer stays in `PrinterLog.prints` and is mirrored into the GLPI asset counter field as a label count; it is not converted to pages. No B/W/color is inferred, no subcounters are summed, and copies/scans/fax are excluded.
- Standard network discovery now runs for all makes/models through IF-MIB `ifPhysAddress`, `ifDescr`, `ifType`, MIB-II IPv4 `ipAdEntIfIndex`/`ipAdEntNetMask`, and RFC 4293 IP-MIB `ipAddressIfIndex` for IPv4/IPv6. It joins IP and MAC using `ifIndex`, and only selects a MAC when one interface's IP exactly matches the configured printer IP. Firmware that does not publish these tables leaves the values unavailable rather than guessed.
- Zebra enterprise interface MIB is retained as an additional collector. A conflicting exact MAC between Zebra and standard MIB sources blocks identity. Binary six-byte MAC addresses are handled before whitespace/NUL trimming.
- When the printer serial is absent, MAC/UUID lookup can be used for any manufacturer if a valid MAC comes from an exact interface/IP match. `Printer.uuid` must already contain the normalized MAC, the search must return exactly one Printer, and the individual GET must verify the same UUID again. UUID is never written by the application.
- REST V1 still discovers the UUID search field dynamically. V3 still requires the authenticated `printer_lookup_by_uuid_mac` feature from `smnpprinterapi` 1.0.1. No API fallback or plugin update was added in 1.1.35.
- No SQLite migration; schema target remains 9. The V3 companion plugin remained at 1.0.1 in 1.1.35.

## Operator notes for counter and network behavior

- For a label printer whose only cumulative total is Zebra `prints`, the GLPI Printer asset's `last_pages_counter` now mirrors the odometer value so it is visible on the asset page. The daily native `PrinterLog` still stores `prints`, preserving label semantics. This display field is a generic GLPI counter slot; the app diagnostic/result explicitly reports that the value is labels, not pages.
- For other manufacturers, standard interface MAC/IP details appear when the firmware publishes IF-MIB and IP-MIB tables. If not, check whether the device's read-only SNMP view exposes `ifPhysAddress` and either `ipAdEntIfIndex` or RFC 4293 `ipAddressIfIndex`; a successful basic `sysDescr` or `Printer-MIB` response does not guarantee these tables are available. IPv6 link-local entries with a scope/zone suffix are left unavailable until that scope can be matched without ambiguity.
- For MAC fallback in GLPI, manually set the existing Printer asset's UUID to the exact MAC belonging to its configured IP. Serial remains primary if available. Never put model, IP or arbitrary interface MAC in UUID.

## Changes in 1.1.34 — Zebra MAC identity through GLPI UUID

- Zebra `zbrNetIfGenMacAddress` and `zbrNetIfTcpIpAddr` tables are read and joined by the same interface index. The application selects an identity MAC only when exactly one interface IP equals the registered printer IP; ambiguous or missing matches are rejected.
- The normalized MAC is looked up in GLPI's existing `Printer.uuid` field. Serial remains the primary identity; MAC/UUID is used only when SNMP does not publish the standard printer serial.
- REST V1 calls `listSearchOptions/Printer?raw=true`, locates the option with `table=glpi_printers` and `field=uuid`, then searches using that discovered numeric option ID. It does not rely on a hard-coded GLPI search field ID.
- V3 companion plugin `smnpprinterapi` is advanced to 1.0.1. It adds `GET /PrinterTelemetry/Printers?uuid={MAC}`; the route normalizes the input, queries native `Printer` records, enforces read permissions, and rechecks each stored UUID. Status advertises `printer_lookup_by_uuid_mac`.
- The application requires the new V3 feature before using the UUID route. A missing or old plugin returns a clear error and does not attempt legacy REST V1.
- After search, both modes GET the individual Printer and verify exact identity again. Zero matches, multiple matches, incomplete lookup, missing V1 UUID search option, invalid MAC, or mismatched UUID stop before writes. No printer creation, UUID update, serial substitution, inventory change or stock operation was added.
- The app reports the selected MAC/interface in the Zebra diagnostic and shows the verified MAC ↔ UUID identity in synchronization details.
- No SQLite migration; schema target remains 9. Existing `storage` files and application encryption key are preserved.

## Brother QL label-printer behavior in 1.1.37

- The QL diagnostic reads Brother status OID `1.3.6.1.4.1.2435.3.3.9.1.6.1.0` and parses the 32-byte ESC/P status payload documented for the supported QL models. It displays model code (where recognized), loaded-media presence/type and decoded status/error flags. Raw response bytes are retained as hex for support.
- The status object is read-only and diagnostic-only. It does not report roll percentage or remaining labels, so SMNP Printer deliberately does not calculate either value.
- Brother QL Printer-MIB placeholder rows are omitted from `supplies` only if the Brother status response is valid and the row is exactly `Thermal`, class 1, type 2, unit 2, level -2. The omitted row's values and reason remain available in `device.ignored_printer_mib_supply_rows`; it cannot enter GLPI consumable mapping.
- Percentage-source classification now requires a non-negative numeric level. A negative/missing Printer-MIB sentinel cannot be called reported/calculated and cannot display the contradictory calculation note.
- The current counter / daily history path is unchanged. For the sample QL-810W, the unit-verified Printer-MIB total `12414` is still written to `Printer.last_pages_counter` and `PrinterLog.total_pages` in V1/V3. No `PrinterLog` field is renamed and no label count is inferred from media status.
- No SQLite migration. Schema target remains 9; companion plugin remains SMNP Printer API 1.0.2.
- Simulated test coverage only; verify the actual status payload and media state on the target QL-810W in Windows Server/IIS before considering it production-verified.

## Operator preparation for MAC/UUID fallback

1. In GLPI, open the existing **Printer** asset and set its native **UUID** field to the MAC returned by SNMP, formatted as uppercase octets separated by colons, for example `00:07:4D:6B:C2:A8` (use the actual MAC from that device; the example is not a production value). This applies to Zebra enterprise MIB and other brands that publish standard IF-MIB/IP-MIB.
2. Run the SNMP diagnostic in SMNP Printer. Confirm the selected MAC belongs to the interface whose IP matches the printer's configured IP. If no exact interface match is shown, do not proceed with GLPI sync.
3. Synchronize that printer. The result must explicitly state `MAC ↔ UUID exactos` and the target GLPI printer ID. Verify V1 and V3 separately if both modes are deployed.
4. Never set the model name, IP address, hostname, a non-network vendor identifier, board serial or printhead serial in UUID as a substitute. This release does not populate or change GLPI UUID automatically.
5. For V3, update/activate the bundled companion plugin as `smnpprinterapi` 1.0.7 in `<GLPI_ROOT>/plugins/smnpprinterapi`; verify `/PrinterTelemetry/Status` reports `printer_lookup_by_uuid_mac` before the first sync. V1 does not require this plugin update.

## Verified findings in the supplied 1.1.30 source

- Bulk UI sent one HTTP request per printer. Each request acquired and released `storage/glpi-sync.lock`, leaving a gap where the scheduled task could start between printers in the same batch.
- GLPI sync/catalog exception text was truncated to 500 characters in multiple server paths, even though the UI displayed the complete JSON it received.
- Manufacturer and CartridgeItem POST responses were trusted without an obligatory exact GET read-back when HTTP 2xx and an ID were returned.
- Compatibility POST was treated as successful on HTTP 2xx without verifying the exact printer-model relationship with GET.
- The existing lock test used static source assertions only; it did not prove that two PHP processes contend on the same file lock.
- The in-app bulk `<dialog>` was already present; the browser-native `window.confirm()` call was absent in the supplied source.
- Existing bulk target construction already used the active registered-printer set rather than the current visible filter.

## Changes in 1.1.33

- Restored progressive per-printer rendering for the global sync panel.
- The browser polls a short authenticated endpoint that reads committed per-printer results from `glpi_bulk_sync_runs`; IIS/FastCGI response buffering no longer delays the UI.
- The actual work remains one server-side sequential batch, one shared lock, one frozen V1/V3 configuration, and the same runner for every active printer. No separate sync POST is created per printer.
- Migration 009 adds a unique nullable `poll_token_hash`; the browser creates a cryptographically random one-time token, and only its SHA-256 digest is stored. Poll requests require the normal authenticated session and CSRF token.

## Changes in 1.1.32

### Zebra enterprise MIB support

- The SNMP diagnostic recognizes Zebra enterprise OIDs under `1.3.6.1.4.1.10642`, including devices whose reported `sysObjectID` is a descendant such as the supplied ZT230 value `.10642.1.1`.
- Added read-only reads for Zebra model, firmware, Plug-and-Play identification, MIB version, general Device ID and related values. Unsupported objects retain their OID and SNMP error for diagnosis rather than being silently treated as zero.
- Added `zbrOdometerTotalLabelCount` (`1.3.6.1.4.1.10642.3.1.7.0`). The value means lifetime labels printed and maps only to native `PrinterLog.prints`; it is not mapped to `total_pages`, B/W or color counters.
- Added read-only ribbon details (`1.3.6.1.4.1.10642.47.1.*`) and loaded media-roll table values (`1.3.6.1.4.1.10642.48.1.4.1.*`). They remain a Zebra diagnostic section and do not populate GLPI toner/cartridge fields.
- `zbrPowerSerialNumber` is displayed as a candidate serial for physical-label comparison, but is not used for GLPI asset matching automatically. The Zebra unique ID, MLB serial, printhead serial and other component serials are not treated as the printer chassis serial. Exact serial validation remains unchanged.
- The same lifetime-label scalar collected for diagnostic detail is reused by the page-counter mapper; no second GET is sent for that OID during one diagnostic. The `glpi-printer-sync-test.php` regression also asserts that the resulting `prints` field is preserved by both the REST V1 and High-Level API V3 `PrinterLog` write/read-back paths; the V3 companion plugin already whitelists this native field, and its contract suite now asserts that explicitly.

### Disabled-printer SNMP action

- The dashboard renders **Probar SNMP** as disabled for rows with `enabled = 0`; it cannot be opened with a normal user click.
- The browser event handler also skips disabled diagnostic controls.
- The `diagnose_snmp` POST handler queries only `enabled = 1` printers and returns an explicit validation error if a record is missing or disabled. A manually constructed POST cannot bypass the dashboard state.

### Schema and test coverage

- No SQLite migration was added in 1.1.32; schema target was 8. Application version advanced from 1.1.31 to 1.1.32.
- Added `tests/snmp-zebra-mib-test.php` with fake SNMP responses for OID detection, model/firmware and Plug-and-Play reads, counter mapping, label/page distinction, serial semantics, ribbon/media parsing, OID errors and disabled-printer enforcement.
- These are local contract tests with simulated SNMP responses. The supplied ZT230 SNMP output did not include responses to Zebra enterprise OIDs, so actual support on that printer remains to be confirmed with the new diagnostic on the Windows/IIS host.

## Changes in 1.1.31

### Global synchronization and locking

- Replaced the client-side per-printer request loop with one authenticated `sync_glpi_bulk` request that streams NDJSON progress events.
- Added `app_run_glpi_bulk_sync()` in `app/integrations.php`. It acquires `glpi-sync.lock` once, reads all `enabled = 1` printers directly from SQLite, snapshots the selected GLPI configuration after lock acquisition, and calls the shared registered-printer runner sequentially with that same configuration and the already-held-lock flag.
- Individual failures become complete per-printer error results and do not prevent the following printers from running. The lock is released in `finally` after the batch.
- The server rejects a stale API mode if the selection changed after the confirmation modal was rendered.
- The scheduled worker now also snapshots `app_glpi_sync_config()` once after acquiring the common lock and passes that snapshot to each printer. It no longer clips exception summaries to 500 characters.
- The PHP session mutex is released before the long-running batch request so the same administrator session is not held for the network duration.

### SQLite history and diagnostics

- Added migration `008_glpi_bulk_sync_history.php` creating `glpi_bulk_sync_runs` with API mode, run status, counts, full result JSON, summary and timestamps.
- Each printer result is persisted to the batch JSON immediately after it completes; the final run status and counts are written when the batch finishes.
- Removed 500-character clipping from the GLPI sync/catalog diagnostic paths and redacts common credential keys if echoed in an API error response.
- The UI shows IP, full printer name, state, summary, checks, counter, PrinterLog, consumables and catalog details. Per-printer JSON is expandable/copyable; the full batch report can also be copied.

### Counter and consumable write verification

- After updating `last_pages_counter`, the common engine GETs the same GLPI printer again and verifies both the exact serial and expected counter value. A 2xx response without the expected persisted value is `verification_failed`; dependent PrinterLog/consumable writes are stopped for that printer.
- Each SNMP-published consumable property is checked against a fresh `Printer_CartridgeInfo` read. The result requires exactly one matching final row and the exact expected percentage. Unknown/unpublished properties are not overwritten.
- Duplicate cleanup is not accepted based on DELETE/PUT status alone: a final GET after cleanup must show one row for the published property.

### Catalog POST/PUT verification

- Manufacturer creation is followed by exact-name GET lookup; when POST returned an ID, the read-back ID must match.
- CartridgeItem creation is followed by exact SKU/reference and manufacturer GET lookup; when POST returned an ID, the read-back ID must match.
- Compatibility creation is followed by GET of the exact CartridgeItem-to-PrinterModel relation, even when POST returned 2xx.
- Ambiguous POST responses are never replayed. A GET may establish that the exact write committed; absent, ambiguous or mismatched read-back fails closed.
- These checks go through the selected transport adapter, preserving V1/V3 behavior. Existing stock-unit and inventory protections remain: no `Cartridge` units, stock movement or printer creation.

## API behavior and parity

- Manual individual synchronization uses the selected API configuration through `app_sync_registered_printer()`.
- Global synchronization uses the same runner and selected configuration snapshot for all printers in the batch.
- Scheduled synchronization uses the same runner and a single selected configuration snapshot for the whole scheduled run.
- V1 credentials/endpoints remain isolated from V3 OAuth credentials/endpoints.
- V3 continues through `smnpprinterapi` routes; a missing/unavailable plugin route fails explicitly and does not fall back to V1.
- V1 and V3 catalog read-back operations use the same shared catalog engine and adapter-specific request paths.

## SQLite and Windows/IIS notes

- `PRAGMA busy_timeout = 60000` is still applied before journal inspection; WAL is only enabled when needed and `synchronous = NORMAL` is applied per connection.
- `flock` on `storage/glpi-sync.lock` is the cross-process synchronization mechanism. The IIS Application Pool identity and Task Scheduler identity must both have Modify rights on the same application `storage` directory.
- A new PHP process-level test proves exclusive contention between two CLI PHP processes in this Linux audit environment. It does not reproduce IIS FastCGI or Windows file-sharing semantics; run `php tests/glpi-sync-lock-process-test.php` from the application directory under the same PHP CLI build used by Windows/IIS as an additional deployment check.
- From 1.1.33, the UI reads each committed result through short authenticated SQLite polling requests; immediate per-printer display no longer depends on IIS/FastCGI streaming or NDJSON flush behavior.
- The application does not replace `storage/printers.sqlite`, `storage/.application-key`, encrypted settings or SNMP profiles. Back up the full `storage` directory before deployment.

## 1.1.32 validation update

- Executed all 19 standalone PHP `*test.php` scripts; each process exited with code 0. The two suites that explicitly require the PHP `PDO_SQLite` extension (`glpi-sync-config-test.php` and `snmp-v3-migration-test.php`) reported SKIP because this runtime does not load that extension.
- The existing GLPI regression suites passed: API modes 57 assertions, settings separation 12, App-Token handling 7, scheduled sync 18, global sync 17, printer/catalog sync 174, lock behavior 12 plus a 5-assertion independent-process lock test, and V3 plugin contract 25 (including the native `prints` PrinterLog field).
- The new Zebra/inactive-printer suite passed 24 assertions, including a simulated unavailable media-table column that preserves the SNMP agent's error, no duplicate lifetime-counter GET, label-vs-page semantics, and UI plus backend disabled-button checks.
- `php -l` is run against every PHP file in the application, plugin, migration, script and test directories. `node --check public/assets/app.js` and `node tests/diagnostic-copy-test.js` are run before packaging.
- Zebra SNMP values are simulated in the new regression suite. The uploaded ZT230 test report only proves that its SNMP agent answered; it does not include a response from the Zebra enterprise scalar/table OIDs. Actual ZT230 MIB support therefore remains unverified until the new diagnostic is run against `10.10.90.158`.
- No live GLPI V1/V3 writes, Windows Server/IIS test or production SNMP query was performed. This release is a locally validated build, not a production-verified release.

## Validation performed in this audit environment

- PHP runtime: 8.4.24 CLI; PDO core is loaded, but `pdo_sqlite` is not installed.
- Node.js: 22.16.0.
- PHP lint: all PHP source/test files passed `php -l` (checked again before packaging).
- JavaScript syntax: `node --check public/assets/app.js` passed.
- API mode suite: 57 assertions passed.
- API URL/credential separation: 12 assertions passed.
- App-Token clear/source checks: 7 assertions passed.
- Scheduled sync: 18 assertions passed.
- Bulk UI/server-runner contract: 17 assertions passed.
- Printer synchronization/catalog suite: 174 assertions passed; the PHP SQLite history assertion was skipped because `pdo_sqlite` is unavailable.
- Shared lock static suite: 12 assertions passed.
- Cross-process lock: 5 assertions passed using two independent PHP CLI processes.
- V3 plugin contract suite: 25 simulated route/permission assertions. The printer-sync suite additionally exercises both successful and deliberately stale V3 counter/consumable read-backs; no production GLPI connection was made.
- The separate `glpi-sync-config-test.php` requires PDO_SQLite and was skipped because the extension is unavailable.
- Python SQLite 3.46.1 can validate the migration DDL, but that is not a substitute for the skipped PHP PDO_SQLite integration suites.
- No live GLPI V1/V3 request was made. No Windows Server/IIS runtime load test was available. The release is not described as production-verified.

## Production evidence still needed to identify the original intermittent catalog failure

The uploaded files did not include redacted production GLPI response bodies, the SQLite sync-history rows, or IIS/PHP logs from the failed batch. Therefore the exact cause of the first five catalog errors cannot be proven from this archive alone. The automatic toner-model option was not established as the root cause: it activates manufacturer/model/compatibility writes, but there is no production response evidence linking that setting to the failures. The code defects above were confirmed directly in 1.1.30 and have regression coverage; the new global lock removes the proven inter-request lock gap, while exact GET read-back and complete diagnostics make future catalog failures distinguishable. Compare the next production run's full JSON/history with GLPI's HTTP status/message to establish whether the original catalog failure was a transient read, permissions, conflicting records, or another server response.

## Deployment

1. Back up the entire existing `storage` directory.
2. Extract the 1.1.42 ZIP over the existing application directory. The directory name itself does not need to change.
3. Preserve `storage/printers.sqlite`, `storage/.application-key`, and any SQLite WAL/SHM files. Do not replace them.
4. Ensure the IIS Application Pool identity and Task Scheduler identity both have Modify permission on `storage`.
5. Recycle the IIS Application Pool. The app applies migrations 008 and 009 automatically on the next request.
6. Run `scripts/install-glpi-auto-sync-task.ps1` once as administrator to rename the existing task to **SMNP Printer - GLPI Auto Sync**. It continues to invoke `bin/glpi-auto-sync.php` and reads the selected API mode from SQLite.
7. Test one individual printer in the currently selected API mode, then the global operation, and inspect its per-printer JSON and the global-run history. Perform a separate V1 and V3 test before treating both modes as accepted in that GLPI installation.
8. Confirm that each printer result appears before the full batch completes. Version 1.1.33 and later poll the committed SQLite run record, so this no longer depends on IIS/FastCGI streaming behavior.

## Important files

- `app/integrations.php` — read-only Lexmark Private MIB counters, printer info/status and interface metadata; no private job tables or SNMP SET.
- `public/assets/app.js` — Lexmark diagnostics and robust copy handling for native modals and bulk reports.
- `tests/snmp-lexmark-mib-test.php` — documented Lexmark OID coverage and rejection of unsupported OID guesses.
- `tests/diagnostic-copy-test.js` — HTTP/HTTPS Clipboard API fallbacks and modal/bulk handler activation-order checks.
- `tests/snmp-zebra-mib-test.php` — Zebra enterprise OID, label counter mapping and disabled-printer diagnostics regression.

- `app/bootstrap.php` — application version 1.1.42, schema target 9, SQLite pragmas/migrations.
- `database/migrations/008_glpi_bulk_sync_history.php` — global execution history table.
- `database/migrations/009_glpi_bulk_sync_poll_token.php` — hashed one-time progress token index.
- `app/integrations.php` — V1/V3 adapter, exact catalog read-back, shared lock, global batch runner, current-counter fallback and standard/vendor network discovery.
- `public/index.php` — authenticated global-run and progress-poll endpoints, plus in-app confirmation modal.
- `public/assets/app.js` / `public/assets/app.css` — incremental progress, full details and copy actions.
- `bin/glpi-auto-sync.php` — selected-mode snapshot and whole-run lock for the scheduled worker.
- `tests/glpi-printer-sync-test.php` — V1/V3 simulated printer/catalog synchronization, MAC/UUID identity and current-counter read-back regressions.
- `tests/snmp-network-mib-test.php` — IF-MIB/IP-MIB IPv4/IPv6 joins, exact IP-to-MAC matching, binary MAC normalization and counter fallback semantics.
- `tests/glpi-sync-lock-process-test.php` and `tests/glpi-sync-lock-worker.php` — real cross-process lock test.
- `tests/glpi-bulk-sync-ui-test.php` / `tests/glpi-sync-lock-test.php` — server-side batch and shared-lock contract checks.
- `DEVELOPMENT_RULES.md` — mandatory V1/V3 parity rules.

## 1.1.35 validation update

- All 37 PHP files passed `php -l`; `node --check public/assets/app.js` passed, and all 6 diagnostic-copy JavaScript assertions passed.
- 21 PHP test scripts were invoked: 19 completed with assertions and no failures; `glpi-sync-config-test.php` and `snmp-v3-migration-test.php` explicitly skipped because PHP `PDO_SQLite` is unavailable. The printer-sync suite also skipped its SQLite-history-specific assertion for the same missing extension.
- `glpi-printer-sync-test.php` passed 204 assertions. It covers V1 and V3 mirroring of Zebra `prints` and non-Zebra cumulative totals into `Printer.last_pages_counter`, while preserving original `PrinterLog` metrics and verifying the GLPI asset. It retains duplicate UUID, individual GET mismatch and missing V3 feature regressions.
- `snmp-network-mib-test.php` passed 26 assertions, including IF-MIB/IP-MIB joins, legacy IPv4 and RFC 4293 IPv4/IPv6 indexes, exact configured-IP selection, netmask reporting, binary MAC normalization with leading zero octets, missing/ambiguous cases, source conflicts and current-counter fallback rules.
- `snmp-zebra-mib-test.php` passed 40 assertions; V3 plugin contract passed 30 assertions. Global/scheduled, bulk-poll, API-mode, cross-process lock and JavaScript tests also passed.
- Tests use fake SNMP sessions and HTTP transports. No live device SNMP poll, live GLPI V1/V3 write or Windows Server/IIS test was conducted. The build is locally regression-tested, not production-verified.

## 1.1.33 validation update

- Added migration 009 to store a unique SHA-256 digest of the client-generated 256-bit progress token; the raw token is never stored.
- The bulk route now performs one long server-side sync request and returns a final JSON result. A separate authenticated, CSRF-protected polling request reads only newly committed per-printer results from SQLite.
- The client inserts each result immediately after the next 650 ms poll observes its persisted row. The result list, full JSON expansion, individual copy and final global copy remain available.
- This removes dependence on FastCGI/IIS streaming flush behavior without reverting to one sync request per printer or releasing the shared file lock between printers.
- The global-sync UI contract suite passes 20 assertions; the independent progress-reader suite passes 11 assertions, including both API-mode labels, offset slicing, completion state, invalid-token rejection and hash-only lookup.
- All 35 PHP files pass `php -l`; `node --check public/assets/app.js` and `node tests/diagnostic-copy-test.js` pass. The other existing test suites were rerun; the two suites requiring PDO_SQLite remain skipped because this PHP runtime does not load that extension.
- Migration 009 was exercised independently with SQLite 3.46.1: existing history rows were preserved, a new hash could be inserted, and the unique index rejected a duplicate. This does not substitute for PHP PDO_SQLite or a Windows/IIS run. IIS progressive timing still requires confirmation on the Windows deployment host.

## 1.1.34 validation update

- Zebra MIB test suite passed with 36 assertions, including exact interface-index joins, exact configured-IP selection, ambiguous interface rejection and MAC normalization.
- GLPI printer synchronization suite passed with 191 assertions, including V1 dynamic UUID search-option discovery and exact MAC/UUID verification, V1 duplicate and read-back mismatch rejection, V3 companion UUID route, V3 feature gate and no V1 fallback. The existing SQLite-history assertion was skipped because PHP `PDO_SQLite` is not installed in this validation runtime.
- GLPI V3 plugin contract suite passed with 29 assertions, including plugin version 1.0.1, advertised UUID/MAC feature and native Printer.uuid comparison.
- The Zebra MAC diagnostic displays all interfaces and clearly identifies the selected MAC only when exactly one interface IP equals the registered IP. Sync details display the verified MAC/UUID pair.
- No SQLite schema change; schema remains 9. PHP lint and JavaScript checks are listed in the release validation report.
- HTTP and SNMP paths were exercised with simulated transports. No live GLPI endpoint or Zebra printer was contacted; no Windows Server/IIS production test was performed.


## Current handoff — SMNP Printer 1.1.58

- Current application version: 1.1.58. SQLite schema target: 11; this release does not introduce a database migration.
- The top navigation now includes an explicit Home control between the theme picker and Settings. The brand mark is informational rather than a link. SVG icons identify the main navigation, printer operations, profile forms, diagnostics, and session actions.
- Dynamic JavaScript button labels preserve their existing SVG icon while changing to progress, success, or recovery text.
- GLPI integration remains native REST API V1 only. Independently managed sessions capture any issued Session-Token as soon as the response is received and attempt `killSession` in `finally`; cleanup failures do not overwrite the operation result.
- Consumable alert processing reuses the authenticated printer-sync session. An earlier-ticket status lookup now has its own guaranteed cleanup path.
- Regression coverage includes the GLPI V1 session lifecycle and navigation/icon behavior. CI selects the latest stable patch in PHP 8.6 and the latest stable Node.js release.
- No pull request has been merged as part of this handoff; the release branch is intended for review and validation before merge.


## 1.1.58 – GLPI transport compatibility

- GLPI REST API V1 accepts both HTTP and HTTPS. HTTP supports isolated/offline LAN deployments without certificates and displays a transport warning because GLPI tokens are not encrypted in transit.
- HTTPS retains cURL TLS peer and hostname verification. Redirects remain disabled; certificate checks are not globally bypassed.
- Incident creation and existing-ticket relationship recovery validate and normalize the configured V1 URL before transmitting credentials.
- Regression coverage includes HTTP LAN URL normalization, HTTPS validation behavior, an HTTP warning diagnostic and rejection of unsupported schemes.
- README deployment guidance now documents HTTP-only internal environments and keeps HTTPS as the preferred transport.
- Application version was incremented to 1.1.58; SQLite schema remains 11 and no migration is required.
- GitHub Actions passed all four jobs on the release commit: PHP 8.6 full regression suite, mocked SNMP suite, Node.js browser assets and deployment-package/repository hygiene. No live GLPI/IIS validation is claimed.
