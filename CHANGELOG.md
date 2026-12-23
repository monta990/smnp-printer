# Historial de cambios — SMNP Printer

Este archivo registra las modificaciones por versión, de la más reciente a la más antigua. Para conocer el propósito, las funciones actuales, los requisitos y la operación del producto, consulta [README.md](README.md).

**Estado vigente en 1.1.68:** integración GLPI REST API V1 exclusivamente; no se incluye ni se requiere un plugin adicional de GLPI. Las referencias a High-Level API V3 y al complemento `smnpprinterapi` en versiones anteriores describen el desarrollo histórico de esas entregas, no forman parte de la arquitectura actual.

## 1.1.68 - 2026-12-23

- Los tickets automáticos de consumibles y pérdida de comunicación toman el solicitante (`Printer.users_id`), técnico asignado (`Printer.users_id_tech`) y ubicación (`Printer.locations_id`) del activo Printer verificado.
- Cada perfil SNMP permite configurar un ID numérico de categoría ITIL; los tickets de las impresoras asignadas al perfil heredan esa categoría.
- Los actores se envían mediante las claves nativas de GLPI REST V1 (`_users_id_requester` y `_users_id_assign`). Los campos opcionales ausentes o en cero conservan los valores predeterminados de GLPI.
- La migración SQLite 015 agrega `snmp_profiles.itilcategories_id` sin modificar perfiles existentes. Se amplían las pruebas de mapeo, validación y compatibilidad de ambos flujos de tickets.
- En alertas de consumibles, la categoría, los campos del ticket y el JSON se preparan antes del estado `creating`. Los errores de preparación no bloquean reintentos; el marcador continúa precediendo el POST remoto para evitar duplicados.

## 1.1.67 - 2026-12-23

- La conciliación de tickets pendientes ya no bloquea un nuevo episodio bajo: consulta el estado del ticket anterior, lo reutiliza si sigue abierto y crea un ticket nuevo solo después de comprobar que el anterior está resuelto/cerrado.
- El seguimiento de recuperación solo se considera válido cuando GLPI confirma que es público. La búsqueda paginada de `ITILFollowup` respeta `range` y evita duplicar notas.
- Se amplían las pruebas para seguimiento privado, paginación, reintento, ticket terminal durante un nuevo episodio, permisos de configuración y documentación de perfiles PHP separados.
- No requiere migración; el esquema SQLite permanece en 14.

## 1.1.66 - 2026-12-23

- Antes de cerrar un ticket por recuperación de consumible, se registra y verifica un seguimiento público con el nombre del consumible instalado, la impresora y el porcentaje actual reportado por SNMP.
- El cierre solo se envía después de confirmar el seguimiento en el historial del ticket. Si la escritura o verificación falla, el ticket permanece abierto y la operación se reintenta en sincronizaciones posteriores.
- Una referencia estable por episodio evita duplicar seguimientos si GLPI guardó el POST pero la respuesta se perdió. Los tickets que ya estaban cerrados antes de esta entrega no se modifican retroactivamente.
- Se amplían los permisos GLPI documentados con lectura y creación de ITILFollowup. No requiere migración; el esquema SQLite permanece en 14.

## 1.1.65 - 2026-12-23

- Se consolida en esta entrega el ciclo de tickets automáticos por consumibles: creación idempotente, asociación nativa `Item_Ticket`, cierre al recuperar el consumible, verificación posterior del estado 6 y distinción entre tickets resueltos (5) y cerrados (6).
- Las filas históricas ya marcadas `recovered` se reconcilian cuando la lectura SNMP alcanza el umbral de recuperación. Antes de cerrar se consulta el ticket y se verifica la relación exacta con la impresora GLPI asignada; nunca se crea una relación retroactiva si el activo original no puede probarse.
- Aviso operativo: una fila histórica `recovered` con un ticket abierto y vínculo exacto se cerrará en la primera sincronización que alcance recuperación, incluso si un técnico lo dejó abierto o lo reabrió antes de instalar esta versión. Revisar esos tickets antes del despliegue.
- Los tickets heredados sin activo asociado se adoptan únicamente cuando GLPI confirma que la relación exacta ya existe. Si se confirma que el vínculo no existe, el caso permanece como advertencia de revisión manual, pero no suma un fallo técnico en cada sincronización; los errores reales de consulta sí se contabilizan.
- Si un ticket heredado sin activo guardado ya estaba resuelto o cerrado mientras el consumible continúa bajo, se limpia su referencia y se conserva activo el episodio local. No se genera un ticket sustituto hasta alcanzar recuperación y comenzar un nuevo episodio bajo.
- Los cierres o vínculos pendientes se reintentan en sincronizaciones posteriores mientras la lectura siga por encima del umbral de activación, incluso en la banda de histéresis. Antes del PUT de cierre se vuelve a leer el ticket; la secuencia GET/PUT no es atómica y conserva una ventana de concurrencia documentada.
- Los estados de vínculo no verificable, cierre pendiente y ticket heredado terminal quedan visibles como advertencias. Después de confirmar un cierre en esta versión, una reapertura manual posterior no provoca otro PUT para el mismo episodio.
- Los umbrales se configuran por separado: activación predeterminada 15% (rango 1–99%) y recuperación predeterminada 25% (rango 1–100%, siempre superior a la activación). Es posible usar activación al 99% y recuperación al 100%.
- La cuenta técnica GLPI necesita permisos para crear, leer y actualizar `Ticket`, crear `Item_Ticket` y leer `Printer`. La validación del permiso de cierre y el comportamiento en una instancia GLPI real siguen siendo comprobaciones previas al despliegue.
- El caso real Canon imageFORCE 1643/P (T06 Black al 99%, Printer #7, ticket #1597) y las rutas de adopción heredada, ticket terminal sin duplicado, reintento, concurrencia y umbrales independientes quedan cubiertos por regresiones.
- Versión de aplicación: 1.1.65; esquema SQLite: 14 (sin migración).

## 1.1.61 - 2026-12-19

- Se añadió una casilla independiente en el listado principal para habilitar o deshabilitar la creación automática de tickets por consumibles en cada impresora. La opción está activada por defecto para impresoras existentes y nuevas.
- La preferencia se almacena en SQLite mediante la migración 014. El cambio solo controla la creación de nuevos tickets: SNMP, contador, PrinterLog, niveles de consumibles y el seguimiento local de recuperación continúan funcionando aunque la casilla esté desactivada. Si se reactiva mientras el consumible continúa bajo el umbral, se puede crear el ticket del episodio vigente.
- La sincronización manual, global y programada utiliza la misma preferencia por impresora. Se vuelve a consultar en SQLite al comenzar cada impresora, de modo que los cambios realizados durante una ejecución por lotes se aplican a los equipos que aún están pendientes. No se modifican ni eliminan tickets creados anteriormente.
- Al iniciar un nuevo episodio de consumible bajo, se limpia la referencia local a un ticket previo que GLPI ya reporta como resuelto o cerrado. Esto evita que un ticket terminal quede reutilizado o bloquee la creación del ticket del nuevo episodio.
- Versión de aplicación: 1.1.61; esquema SQLite: 14.

## 1.1.60 - 2026-12-16

- Se alineó la interpretación de los consumibles Printer-MIB con RFC 3805. Para `prtMarkerSuppliesClass = 4` (`receptacleThatIsFilled`), `prtMarkerSuppliesLevel` representa el espacio libre restante del receptáculo, no el porcentaje de residuo acumulado.
- La regla aplica a todos los fabricantes, modelos y descripciones; se eliminó la excepción exclusiva de Canon MF1538C II. La clase se etiqueta **Receptáculo (espacio libre)** y el porcentaje **Espacio libre restante**, para dejar claro que un 100 % representa disponibilidad y no llenado.
- Las alertas de cualquier receptáculo clase 4 utilizan el umbral configurado de espacio libre restante (15 % por defecto); se activa al alcanzar ese porcentaje o menos y se rearma al superar la histéresis.
- Las etiquetas y metadatos heredados que indiquen porcentaje de llenado se normalizan por clase SNMP para evitar alertas falsas. Los episodios incorrectos anteriores se rearman en la siguiente sincronización cuando el espacio libre vuelve a estar por encima del umbral de recuperación; los tickets ya creados no se eliminan ni se cierran automáticamente.
- Versión de aplicación: 1.1.60; esquema SQLite: 13. La migración 013 vincula cada ciclo de identidad al ID de activo GLPI, persiste evidencia corroborante de serie/MAC y guarda el snapshot y las verificaciones del reinicio.

## 1.1.59 - 2026-12-16

- Se añadió un ciclo de identidad física por impresora local. Cuando cambia el número de serie o la identidad MAC/UUID, el día de detección conserva intactos el contador actual y el PrinterLog final del equipo anterior.
- Desde el siguiente día calendario de GLPI, se autoriza una sola transición controlada: last_pages_counter y todos los contadores SNMP publicados (total, B/N, color, escaneos, impresiones y copias) pueden comenzar con valores inferiores. La transición solo se confirma después de verificar ambos recursos mediante GET; después vuelven a operar las protecciones monotónicas normales.
- La migración SQLite 012 guarda la identidad activa, la nueva identidad pendiente y la fecha efectiva. En instalaciones actualizadas, el estado inicial también se reconstruye desde los resultados exitosos anteriores de glpi_sync_runs, por lo que no se pierde una sustitución detectada justo antes de instalar esta versión.
- Se corrigió la semántica del depósito de tóner residual de Canon imageCLASS X MF1538C II. Para este modelo, el porcentaje SNMP del depósito corresponde al espacio libre restante (no al nivel de llenado): la alerta se activa al 15 % restante, igual que los cartuchos de tóner. El manual oficial de Canon confirma que el equipo muestra el espacio libre restante.
- El estado de una alerta anterior generada por la interpretación invertida se rearma cuando la lectura corregida vuelve a 100 % de espacio libre. Los tickets ya creados no se eliminan ni se cierran automáticamente.
- Las relaciones de tickets de consumibles ahora se leen antes del POST y se verifican después mediante GET sobre Ticket/Item_Ticket. Los reintentos detectan primero si la relación exacta ya existe y no vuelven a crearla. Al rearmar una alerta anterior también se verifica y repara una asociación que una versión previa pudo haber marcado como correcta sin comprobarla.
- Versión de aplicación: 1.1.59; esquema SQLite: 12.

## 1.1.58 - 2026-12-05

- Se habilitó el uso de GLPI REST API V1 mediante HTTP y HTTPS. HTTP permite instalaciones locales aisladas que no cuentan con Internet ni infraestructura de certificados; la prueba de conexión muestra una advertencia explícita porque los tokens viajan sin cifrado de transporte.
- HTTPS conserva la validación del certificado TLS y del nombre del servidor mediante cURL. No se desactiva la verificación TLS y los redireccionamientos continúan bloqueados.
- Se reforzó la validación de URL antes de crear incidencias por impresoras inaccesibles o recuperar relaciones `Item_Ticket`. Se preservan hosts privados IPv4/IPv6, puertos y prefijos de instalación como `/glpi`.
- Se añadieron regresiones para normalización HTTP/HTTPS, direcciones IP locales, prefijos de instalación, advertencia de transporte HTTP y rechazo de esquemas no admitidos.
- Esquema SQLite: 11; no requiere migración.

## 1.1.57 - 2026-12-05

- Se reforzó el ciclo de sesiones GLPI REST API V1: las operaciones independientes cierran la sesión desde `finally`, incluso ante retornos tempranos, errores de transporte y excepciones.
- Se conserva el `session_token` inmediatamente después de recibir la respuesta de `initSession`, antes de validar su estado HTTP, para intentar cerrar una sesión que GLPI haya emitido junto con una respuesta anómala.
- Se añadieron encabezados JSON en todas las inicializaciones y cierres de sesión auxiliares. La consulta del estado de tickets anteriores también garantiza `killSession` mediante `finally`.
- Las alertas de consumibles continúan reutilizando la sesión de sincronización principal. No se cambia el contrato REST V1 ni el esquema SQLite (permanece en 11).

## 1.1.56 - 2026-12-05

- Se añadió el botón **Inicio** entre el selector de tema y Configuración. El logotipo dejó de funcionar como enlace de navegación.
- Se incorporaron iconos SVG a la navegación, operaciones con impresoras, perfiles SNMP, integración GLPI, diagnósticos, formularios y acciones de sesión.
- Los iconos se mantienen alineados mediante estilos SVG accesibles y adaptables al tema.

## 1.1.55 - 2026-12-05

- Se añadieron tickets de incidencia opcionales por impresoras sin respuesta SNMP. La opción está desactivada por defecto; al activarla, abre una incidencia después de 3 intentos consecutivos (configurable de 1 a 20) en sincronizaciones manuales, globales o programadas.
- La impresora se identifica mediante el ID nativo `Printer` guardado en una sincronización GLPI exitosa anterior. Antes de crear el ticket se vuelve a consultar ese activo por ID, se recuperan nombre/serie/entidad disponibles y se asocia con `Item_Ticket`. Si no existe una relación verificable, no se crea un ticket huérfano.
- El estado local de las alertas se guarda en la nueva migración SQLite `011_glpi_unreachable_alerts.php`. Se conserva el ID del ticket para evitar duplicados; si la asociación `Item_Ticket` falla, los siguientes ciclos reintentan solo el vínculo. La recuperación de SNMP rearma el contador, pero no cierra tickets en GLPI.
- La detección significa que no llegó respuesta SNMP; no puede distinguir por sí sola una impresora apagada de una comunidad/usuario incorrecto, un filtro UDP/161 o una pérdida de red. Se incluye esa advertencia en la configuración.
- Se mejoró el estado de conexión GLPI: diferencia URL faltante, User Token faltante, conexión aún no probada, conexión correcta y última prueba fallida. Se sustituyó el mensaje ambiguo `Pendiente` de perfiles SNMP por `Falta configurar` cuando no hay comunidad guardada.
- Se alinearon las casillas y campos de formularios para que los controles checkbox conserven tamaño y alineación nativos. Se retiraron las menciones de una versión específica de GLPI en la interfaz.
- Integración GLPI continúa exclusivamente con REST API V1; no se reinstala ni requiere plugin. Esquema SQLite actualizado a 11.

## 1.1.54 - 2026-12-05

- Se retiró la integración GLPI High-Level API V3: autenticación OAuth2, selector de modo, diagnósticos V3 y adaptador de compatibilidad `PrinterTelemetry`. La aplicación utiliza únicamente GLPI REST API V1.
- Se retiró del paquete el complemento compañero `glpi-plugin/smnpprinterapi`. Esta versión no requiere instalar, activar ni mantener plugins adicionales en GLPI.
- Se conserva la sincronización V1 de los recursos nativos `Printer`, `PrinterLog`, `Printer_CartridgeInfo`, catálogo/compatibilidad de cartuchos y operaciones automáticas `Ticket`/`Item_Ticket`.
- Se conservan los datos y gráficas nativas de `PrinterLog`. Se elimina el selector visual de grupos que inyectaba el antiguo complemento, sin borrar ni modificar históricos o series nativas.
- Se añadió una migración de ajustes al iniciar: prioriza la URL V1 guardada o normaliza la URL compartida/anterior a `/api.php/v1`, preservando el host y la ruta de instalación. Mantiene cifrados los User Token y App-Token V1 y elimina solamente los ajustes OAuth/V3 obsoletos. No modifica los secretos SNMP ni `storage/.application-key`.
- No requiere migración SQLite; el esquema objetivo permanece en 10. El historial `api_mode` anterior sigue siendo legible y las nuevas ejecuciones globales se registran como `legacy_v1`. El soporte de protocolos SNMPv1, SNMPv2c y SNMPv3 permanece sin cambios.

## 1.1.53 - 2026-12-04

- Added configurable automatic GLPI demand tickets for measured SNMP consumable levels. The feature defaults to disabled and can be enabled in GLPI integration settings with a 1–100% remaining-life threshold (default 15%).
- Automatic tickets use the native GLPI REST V1 `Ticket` resource and native `Item_Ticket` relation to attach each request to its existing GLPI `Printer` asset. Ticket details include the device name, serial, IP, location, supply description, measured percentage, threshold and detection timestamp; the ticket inherits the printer's GLPI entity where available.
- Added local SQLite migration `010_glpi_consumable_alerts.php` for per-printer/per-supply alert episodes. Repeated syncs do not create duplicate tickets; a recovery hysteresis rearms the alert. A still-open prior ticket is reused on a later low episode, while a solved/closed ticket allows a new request.
- If ticket creation is confirmed but the `Item_Ticket` association fails, subsequent syncs retry only the relation and never submit a second ticket. Definitive GLPI 4xx rejections (except 408) are retried on the next normal sync; network, 5xx, timeout or unidentifiable outcomes are conservatively blocked from automatic retry to avoid duplicates.
- Filled receptacles (the Printer-MIB `prtMarkerSuppliesClass=4` value, `receptacleThatIsFilled`, such as waste-toner containers) use the inverse threshold: with the default 15% remaining-life setting, an alert is raised at 85% full. These alerts also use recovery hysteresis.
- The automation is explicitly REST V1-only. When High-Level API V3 is selected, the saved option is retained but no ticket or association request is sent; diagnostics and settings explain the limitation. Future V3 support can replace the API adapter when GLPI exposes native ticket-to-asset association.
- Telemetry sync remains independent: an alert failure is surfaced as a partial result and does not roll back printer counters, `PrinterLog` or consumable telemetry. The feature creates no GLPI custom tables and does not write directly to GLPI's database.

## 1.1.52 - 2026-12-04

- Added grouped views to GLPI 12's native PrinterLog chart through the `smnpprinterapi` companion plugin: **Resumen** (total pages, prints, copies), **Desglose B/N y color**, **Escaneos**, and **Otros** (fax, recto/verso and unclassified advanced metrics). Controls are localized in English and Spanish.
- The default chart now opens on the summary group. Users can switch chart groups without mixing scan/fax counters with page-production counters.
- All native `PrinterLog` fields continue to be stored and exported unchanged. The plugin only changes ECharts legend visibility in the browser; it does not discard, recalculate, sum, rewrite or migrate telemetry values.
- Chart assets are loaded only on `front/printer.form.php`, are external files compatible with GLPI CSP, and leave GLPI core files untouched.
- Companion plugin bumped to `smnpprinterapi` 1.0.7. No SQLite migration; application schema remains 9.

## 1.1.51 - 2026-12-04

- Corrected Canon C55xx counter semantics against Canon's published Counter Check definitions: index 101 is `Total 1` (all print jobs), 201 is `Copy (Total 1)`, 301 is `Print (Total 1)`, and 501 is `Scan (Total 1)`. The previous mapper incorrectly assigned index 101 to `PrinterLog.copies`, which produced the observed 560 copies instead of 98 on the Canon imageFORCE 520/P.
- Corrected Canon page breakdowns: indexes 112/113 represent all-job B/W page counts by size; 122/123 represent full/single-colour page counts by size. They now map to `bw_pages`/`color_pages`, never to `bw_copies`/`color_copies`.
- Canon diagnostic labels now show the documented meanings, and the diagnostic always reads and displays both C55xx and LPB tables when available. This makes complementary/fallback data visible even when C55xx already returns rows.
- Added regression coverage using the reported Canon values (101=560, 201=98, 301=462, 501=41) and confirms that totals, copies, prints and scans remain separate. Added coverage for the B/W and colour size buckets.
- Added a one-time, proof-based correction for the current/latest GLPI PrinterLog row when the old `copies` value exactly duplicated `total_pages` under the previous 101=>copies bug. The correction requires current C55xx 101/201 values and the Canon enterprise OID; the V3 companion independently requires the printer's stored GLPI manufacturer to be Canon. All unrelated counter regressions remain blocked.
- Bumped the companion `smnpprinterapi` to 1.0.6 to advertise and independently validate the Canon semantic correction capability. REST V1 performs the same guarded correction directly and does not require the companion plugin. Prior-date history is not rewritten automatically; only the next sync's current/latest point can be corrected safely.
- No SQLite migration or route/payload contract change. Schema remains 9.

## 1.1.50 - 2026-12-04

- Added V3 effective permission diagnostics to the companion `smnpprinterapi` 1.0.5 status response: `Printer READ/UPDATE`, `CartridgeItem READ/CREATE/UPDATE`, `Manufacturer READ/CREATE`, `PrinterModel READ` and `CartridgeItemType READ/CREATE`. The synchronization checks mandatory `Printer READ` and `Printer UPDATE` before attempting writes, while exposing optional catalog rights separately.
- The printer lookup endpoint returns structured HTTP 403 for missing global `Printer READ`, reports entity/item-level candidates hidden by access rules and catches internal PHP exceptions. GLPI logs contain a correlation diagnostic ID; API responses expose safe stage/class/message details without stack traces, tokens or filesystem paths.
- V3 HTTP diagnostics now include response byte length, a sanitized short body preview, JSON parser error and request/correlation ID. HTTP 500 is explicitly classified as an internal server/plugin/DB error, not assumed to be insufficient permissions; HTTP 403 remains the permission response.
- Added regression cases for HTTP 500 internal errors, HTTP 403 permission denial, effective rights reporting and invalid JSON response previews.
- No SQLite migration; schema remains 9. REST V1 is unchanged. V3 requires companion plugin `smnpprinterapi` 1.0.5.

## 1.1.49 - 2026-12-04

- Fixed High-Level API V3 requests to omit `Content-Type: application/json` from body-less GET/DELETE calls. GLPI 12's router attempts JSON decoding whenever that header is present and can reject an empty GET with HTTP 400 `Cuerpo JSON no válido` before extension routes execute.
- The V3 adapter now normalizes headers by method: GET/HEAD/DELETE/OPTIONS omit Content-Type when no body is sent; POST/PUT/PATCH preserve or add JSON Content-Type when a JSON body exists.
- The initial `/PrinterTelemetry/Status` probe uses normalized GET headers as well, fixing the false “Falta la extensión API V3” message when the actual problem is request formatting.
- Added safe per-request V3 diagnostics: method, path (without query string), outgoing Content-Type, body byte count, Authorization scheme without credential value, HTTP status, response Content-Type, Server and JSON keys. OAuth Bearer values are never logged.
- Improved extension-status failure classification: invalid JSON body, 401/403 authentication/permission failures and 404/501 missing routes are reported separately rather than all being described as a missing plugin.
- Added regression coverage for GET/DELETE header removal, preserving Content-Type on JSON writes, Bearer retention, and accurate classification of GLPI's invalid-JSON response.
- No SQLite migration; schema remains 9. No changes to REST V1, companion plugin `smnpprinterapi` 1.0.4 or `/PrinterTelemetry` route contract.

## 1.1.48 - 2026-12-04

- Validated the complete native `PrinterLog` path independently for both REST V1 and High-Level API V3. V1 obtains GLPI's authoritative calendar date from `GET /getFullSession` using its authenticated `Session-Token`; V3 routes the same shared request through the companion `GET /PrinterTelemetry/Session` endpoint with Bearer authentication.
- Added end-to-end regressions for a transient HTTP 503 followed by successful session-date retrieval and verified daily `PrinterLog` creation in both API modes. Added a V1 permanent HTTP 403 case proving that the run reports `glpi_date_unavailable`, does not use the local IIS/CLI date and does not write a history row.
- Fixed loss of successful session-date diagnostics: the PrinterLog upsert result previously replaced the earlier date-attempt and HTTP-status fields. Those diagnostics are now merged into the final result for both V1 and V3.
- The V1 and V3 modes retain separate authentication and transport paths. There is no silent cross-API fallback. Individual, global and scheduled execution still use the same shared synchronization service.
- No SQLite migration; schema remains 9. The companion `smnpprinterapi` plugin remains 1.0.4.

## 1.1.47 - 2026-12-04

- Hardened daily PrinterLog date resolution for manual, global and scheduled syncs. `getFullSession` / V3 `PrinterTelemetry/Session` is retried up to three times for transient HTTP/network failures or incomplete session-clock responses; the app still never falls back to the IIS/CLI local date.
- The per-printer result now records the session-date attempt count and HTTP status. If GLPI does not provide a valid `glpi_currenttime`, the PrinterLog result explicitly reports `glpi_date_unavailable` with the exact failure detail rather than silently implying that a daily point was written.
- Fixed Canon counter fallback: when the C55xx table is present but does not publish a grand total, the LPB `Total 1` counter can fill `PrinterLog.total_pages`. LPB values never overwrite a valid C55xx or Printer-MIB value.
- Added regression coverage for transient session failures, invalid session clocks, and Canon devices that publish C55xx and LPB tables together.
- No SQLite migration. The schema remains 9; the `smnpprinterapi` companion plugin remains 1.0.4. Manual, global and scheduled execution continue to use the same shared synchronization runner and V1/V3 adapter.

## 1.1.46 - 2026-12-04

- Renamed the companion GLPI plugin technical key/folder from the pre-release `printeripmanagerapi` to `smnpprinterapi` before production deployment, aligning the plugin identity with the SMNP Printer project.
- Renamed all GLPI lifecycle callbacks, hook registry keys, metadata constants, controller filename/class, Marketplace manifest and artwork filenames, diagnostics, test paths and installation documentation.
- Bumped the companion plugin version from 1.0.3 to 1.0.4 and the application from 1.1.45 to 1.1.46.
- No production migration or legacy-key compatibility layer is required because the previous plugin package has not been installed in production. If an experimental copy of the old folder exists, remove/replace it with `plugins/smnpprinterapi` and install the new plugin.
- No SQLite migration; schema remains 9. The REST V1 API and V3 route contract (`/PrinterTelemetry`) remain unchanged.

## 1.1.45 - 2026-12-04

- Rebuilt the bundled GLPI companion plugin as a complete GLPI plugin package: added the required `hook.php` lifecycle callbacks for install and uninstall.
- Added safe, idempotent no-op install/uninstall behavior because the bridge owns no tables or settings; uninstall never removes GLPI native printers, counter history, consumables, cartridge models, compatibility relations or stock.
- Corrected plugin author metadata to **Edwin Elias Alvarez** and homepage to the actual `monta990/smnp-printer` repository.
- Added root `logo.png` (256 × 256) for GLPI 12 local Marketplace/plugin-list rendering, a 40 × 40 `catalog-logo.png`, catalog artwork and `smnpprinterapi.xml` metadata.
- Added a standalone installable pre-release `printeripmanagerapi-1.0.3.zip`, package/lifecycle tests and updated install handoff documentation.
- Incremented companion plugin version 1.0.2 → 1.0.3 and application version 1.1.44 → 1.1.45. No SQLite migration; schema remains 9. No V1/V3 endpoint or payload change.

## 1.1.44 - 2026-12-04

- Changed GLPI High-Level API V3 OAuth Client authentication to the standard `client_secret_basic` method: the token request now sends `Authorization: Basic base64(client_id:client_secret)` and keeps only `grant_type=password`, technical username/password and `scope=api` in the form body.
- Applied the same token authentication method to the connection diagnostic and the production synchronization pipeline. Subsequent protected V3 requests continue to use the returned Bearer token; V1 is unchanged.
- This provides an application-side compatibility path for shared Apache/PHP-FPM hosting where an empty Authorization server variable is injected: GLPI 12's HL API router explicitly bypasses its pre-route Bearer validation for Basic authentication, allowing the `/token` route to reach the OAuth grant handler.
- Updated diagnostics to disclose the Basic client-authentication scheme without revealing the encoded header, Client Secret or user password. Basic authorization values are added to the redaction rules.
- Added regression tests proving the Basic header is used, client credentials are not duplicated in the form body, and sensitive credentials/encoded Basic values never appear in diagnostics.
- No SQLite migration, GLPI V1 change, SNMP change, cartridge payload change, or companion plugin update. Schema remains 9 and `smnpprinterapi` remains 1.0.2.

## 1.1.43 - 2026-12-04

- Expanded High-Level API V3 OAuth diagnostics for token acquisition failures: the diagnostic now records the exact token endpoint, method, expected form content type, grant and scope, and explicitly confirms that no Bearer header is sent to `/api.php/token` because the token endpoint issues the token.
- Added safe response context: HTTP status, response content type, `WWW-Authenticate`, server/proxy identification headers, JSON key names, and cURL remote IP plus DNS/connect/total timings when available. Cookies, authorization values, access tokens, client secrets and passwords are never displayed or stored in diagnostic messages.
- Added cause-specific guidance for `Missing Bearer token`, invalid OAuth clients, invalid scope, invalid user credentials/2FA restrictions, and non-JSON or intercepted token responses.
- Kept the OAuth password-grant request contract unchanged: POST `/api.php/token`, form-encoded body, `grant_type=password`, configured OAuth client credentials, technical user credentials and `scope=api`.
- No SQLite migration, SNMP, GLPI V1, PrinterLog, consumable payload, or companion-plugin contract changes. Schema remains 9; `smnpprinterapi` remains 1.0.2.

## 1.1.42 - 2026-12-04

- Fixed a manufacturer-classification false positive where a Lexmark MX522adhe (`sysObjectID` enterprise 641) also activated the Sharp private-MIB diagnostic because the model substring `MX` was treated as proof of Sharp identity.
- Known enterprise `sysObjectID` branches are now authoritative: a recognized device OID cannot fall through to another manufacturer's text/model patterns. Name-based identity remains a fallback only for generic or unrecognized enterprise OIDs.
- Removed the ambiguous `MX + digits` Sharp heuristic. Sharp is identified by its own enterprise 2385 branch or explicit `Sharp` text when no conflicting known enterprise identity exists.
- Added regression assertions using the supplied Lexmark MX522adhe enterprise OID and description; tests confirm that no Sharp private OIDs are queried, conflicting text cannot override Lexmark, and genuine Sharp devices still activate Sharp diagnostics.
- Corrected manufacturer-name resolution to pass numeric enterprise keys as strings to the strict matcher.
- No SQLite migration, GLPI API or payload change, companion plugin change, or printer data change. Schema remains 9; `smnpprinterapi` remains 1.0.2.

## 1.1.41 - 2026-12-04

- Expanded the GLPI `Printer_CartridgeInfo` payload to cover the full standard Printer-MIB supply type range (3–34), including consumables, service parts, finisher materials and less common supplies. Generic type-1/type-2 descriptions are retained as separate text properties when meaningful; incompatible classes and empty/unknown descriptions are rejected.
- Corrected supply semantics: waste ink/wax, ink ribbons, fuser oil, corona wire, fuser-oil wick and fuser oiler are no longer mislabeled as toner waste or maintenance kits. True GLPI-native tags are used where semantics match; otherwise the exact descriptive property is preserved.
- Added native GLPI `remaining`, `max` and `used` properties for class-3 supplies measured in impressions or sheets, only when values share the same valid unit. Counts are sent with explicit units, not as numeric percentages.
- Added manufacturer-specific cartridge information from HP (documented remaining-life enums, state code, estimated yield, pages on supply and kilo-pixels), Brother (textual toner states and estimated remaining pages), Pantum (explicit toner/drum levels, model/yield/use), OKI (current/max supply values and drum/belt/fuser values), Xerox (part/reference/type metadata) and Samsung (component-life counts).
- Standard Printer-MIB readings always win over private readings for the same GLPI property. HP units `ePagesRemaining(1)`, `eEstimatedPagesRemaining(2)` and `eUnknownUnits(3)` are mapped correctly; unknown values are omitted. Values containing `pages` are reserved for genuinely remaining-page metrics so GLPI does not label used/yield values as remaining pages.
- Added simulated GLPI V1 sync/read-back tests for textual states and expanded standard/private property and unit handling. The same shared preparation/writer is used for V1 and V3.
- Only `Printer_CartridgeInfo` is changed. No physical `Cartridge` units, stock, printer identity fields or inventory records are created/modified. No SQLite migration; schema remains 9 and companion plugin remains 1.0.2.
- Validation uses simulated SNMP and GLPI transports. No live printers, production GLPI or Windows Server/IIS were accessed.

## 1.1.40 - 2026-12-03

- Expanded read-only manufacturer diagnostics for Canon (C55xx/LPB counter tables), Kyocera (private identity/capability objects), Ricoh (engine counters, scanner state and type/value table), Konica Minolta (18334 counter scalars), Brother (status/toner/function counters) and Pantum (global lifetime counter, current-toner counter, toner and drum telemetry).
- Added safe Konica/Minolta legacy enterprise identity recognition for roots 2364 and 2590. Legacy devices are not probed with the modern 18334 counter branch unless the device identity also supports it.
- Corrected Konica Minolta copy/print counter OID paths and removed the unverified originals-to-scan mapping. Pantum global lifetime pages are the only private fallback for `total_pages`; unknown legacy table indexes are no longer mislabeled as duplex/copy/print values.
- Added a generic expandable diagnostics renderer for the six manufacturers and expanded viewport use: the main shell no longer has a 1440 px maximum width and the diagnostic modal uses 96vw.
- Added `tests/snmp-vendor-expansion-test.php` with simulated read-only SNMP responses and regression checks. No writable SNMP objects, reset operations, work/job metadata or user data are queried.
- No SQLite migration, schema change, GLPI V1/V3 transport change or companion plugin update. Schema remains 9; `smnpprinterapi` remains 1.0.2.
- Validation uses simulated SNMP/GLPI responses; live printer firmware and production IIS/GLPI were not contacted.

## 1.1.39 - 2026-12-03

- Added read-only HP LaserJet Common MIB diagnostics: panel status/display, paper/door/jam/toner flags, printed-media/mode counters, scanner/ADF/flatbed counts, scanner maintenance metadata and read-only consumable-life/yield/pages-on-supply fields.
- Added read-only Samsung Printer Extension MIB diagnostics: drum, transfer, fuser and roller life counters plus `scmPrtCountTable` read-only columns joined by row index. These component and table metrics remain diagnostic-only; they are not converted into page totals or sent to PrinterLog.
- Added read-only Xerox Host Resources / Printer Extension MIB diagnostics: Printer-MIB group support, device XStatus/conditions, supply descriptions/part numbers and device alert columns.
- Added `tests/snmp-vendor-mibs-test.php` with HP/Samsung/Xerox fixtures, unsupported-device checks and assertions excluding write-capable objects/columns. Added diagnostic UI sections for all three vendors.
- No SNMP SET, reset operations, writable columns, job names, user names, document titles, or work-history tables are queried. Unsupported OIDs remain unavailable and do not alter standard synchronization.
- The existing Printer-MIB current counter, daily PrinterLog metrics, consumable writes and GLPI V1/V3 transports are unchanged. No companion plugin update or SQLite migration; schema remains 9.
- Validation uses mocked SNMP responses only; no live HP, Samsung, Xerox or GLPI production system was contacted.

## 1.1.38 - 2026-12-04

- Added optional, read-only Lexmark Private MIB diagnostics for devices identified under enterprise OID `1.3.6.1.4.1.641`: documented cumulative `pgTotal`, `pgMono` and `pgColor` counters; printer information and status tables; and informational network-adapter metadata.
- Kept standard Printer-MIB as the primary source for the current total counter and consumables. Lexmark private counters fill only missing total/BW/color metrics and never synthesize copy, fax or scan totals.
- Removed unsupported Lexmark OID guesses for copy/fax/scan counters and the non-existent private alerts table. The collector does not read job-history tables or user/job names and never issues SNMP SET.
- Lexmark fields that are not implemented or return unknown remain unavailable and do not create empty PrinterLog fields. Existing MX522adhe Printer-MIB supplies (imaging unit, black cartridge and maintenance kit) retain their standard mapping.
- Fixed the diagnostic-modal and bulk-report copy flows: the clipboard API is called during the original user click before the button is disabled; denied async clipboard writes expose selectable full text and a fresh-click retry inside the open dialog; HTTP/no-API fallback remains synchronous.
- Expanded Lexmark private-MIB, V1/V3 synchronization and modal-copy regression coverage. No SQLite migration and no companion GLPI plugin change; schema target remains 9 and plugin remains 1.0.2.
- SNMP and GLPI transport tests are simulated. No live MX522adhe, production GLPI endpoint or Windows Server/IIS browser session was used.

## 1.1.37 - 2026-12-04

- Added Brother QL label-printer status diagnostics using Brother's documented SNMP status OID `1.3.6.1.4.1.2435.3.3.9.1.6.1.0`. The 32-byte status payload is decoded into model (where known), media presence/type and documented cutter/cover/communication/edge/system errors. The raw bytes and OID remain available in the diagnostic for support.
- Brother QL media status is diagnostic-only. It reports roll/media presence and type; it does not claim remaining labels, roll length, percentage, or create a GLPI toner/cartridge record.
- Suppressed the Brother QL Printer-MIB placeholder row `Thermal` when the exact unknown tuple is present (class 1, type 2, unit 2, level -2) and a valid Brother label-status response confirms the label-printer path. The raw row remains in diagnostic details with an explicit exclusion reason.
- Fixed percentage-source classification globally: a negative or missing Printer-MIB level can no longer be labelled `reported` or `calculated` even when maximum capacity is positive. Unknown/non-quantifiable levels never generate a percentage.
- Preserved the existing GLPI counter behavior. The QL-810W `12414` Printer-MIB value remains `Printer.last_pages_counter=12414` and is written as the native daily `PrinterLog.total_pages=12414`, in both REST V1 and High-Level API V3. The Brother status/MIB change does not alter counter semantics, API payloads, or the companion plugin contract.
- Added dedicated Brother QL parser/diagnostic tests plus V1/V3 regression assertions for current counter and daily history writes, and no consumable write from the non-quantifiable Thermal placeholder.
- No SQLite migration; schema target remains 9. The existing `SMNP Printer API` companion plugin 1.0.2 is unchanged.
- All Brother SNMP and GLPI HTTP tests use simulated responses. No production QL-810W, live GLPI endpoint, or Windows Server/IIS environment was accessed.

## 1.1.36 - 2026-12-03

- Renamed the application product branding to **SMNP Printer** throughout the web interface, browser titles, diagnostic/copy reports, logs, documentation and release metadata. The technical protocol remains correctly named SNMP.
- Renamed the companion GLPI plugin's display name and status identity to **SMNP Printer API**, version 1.0.2. Its pre-release technical plugin ID/folder (`printeripmanagerapi`), route paths and feature contract were stable before the key was renamed in 1.0.4.
- Renamed the Windows scheduled task to `SMNP Printer - GLPI Auto Sync`; the installer removes the previous task name before registering the new task, while the uninstaller recognizes both names. Re-run the installer once as administrator to rename an existing task.
- New OpenSSL AES-GCM secret writes use the SMNP Printer associated-data context. Decryption retains a legacy-only fallback for `Printer IP Manager settings`, preserving credentials encrypted by prior releases. The application key and database must remain untouched.
- No SQLite schema migration and no GLPI asset/inventory changes. Application version increments to 1.1.36; companion plugin increments to 1.0.2.

## 1.1.35 - 2026-12-03

- When no unit-qualified Printer-MIB current counter exists, the application now mirrors one explicit cumulative `PrinterLog.total_pages` or `PrinterLog.prints` metric into the existing GLPI `Printer.last_pages_counter` field. The native PrinterLog property is preserved; Zebra label totals remain `prints` and are labelled as labels in the diagnostic/result rather than being reclassified as pages.
- Counter selection is deterministic: verified Printer-MIB marker first, manufacturer `total_pages` second, explicit `prints` third. The code does not sum counters, infer B/W/color, or use copy/scan/fax totals as an asset counter. Both V1 and V3 write and read back the same selected value through the shared synchronization service.
- Added common read-only network discovery for any make/model whose firmware publishes standard IF-MIB `ifPhysAddress` plus MIB-II `ipAdEntIfIndex` (legacy IPv4) or RFC 4293 `ipAddressIfIndex` (IP-version-neutral IPv4/IPv6). MAC/IP rows are joined by `ifIndex`; only the unique interface with an IP exactly matching the registered printer IP can provide the identity MAC. Interface descriptions, types, netmasks, IPs, MACs and unsupported-column errors are displayed in the diagnostic.
- Zebra's enterprise network MIB remains an additional source. If its exact MAC and the standard IF-MIB/IP-MIB exact MAC conflict, identity is blocked instead of choosing one. Six-byte binary PhysAddress values are normalized before trimming so leading/trailing NUL octets are not lost.
- MAC/UUID fallback now supports any manufacturer when no printer serial is published and a valid MAC is available from an exact interface/IP match. Serial remains primary; GLPI `Printer.uuid` must already contain the MAC and must match uniquely in the search and the individual asset GET. UUID is never written automatically. V1 and V3 remain separate adapters with no fallback.
- Updated the sync details to show the counter's original metric and unit. Added standard network-MIB/current-counter tests and expanded V1/V3 synchronization regressions for Zebra and non-Zebra assets.
- No SQLite migration and no companion plugin change; schema target remains 9 and V3 companion plugin remains `smnpprinterapi` 1.0.1.
- All HTTP/SNMP integration tests use simulated transports; no live printers, production GLPI writes, or Windows Server/IIS verification were performed.

## 1.1.34 - 2026-12-03

- Added serial-less Zebra identity using the MAC read from the Zebra network-interface MIB. MAC and IP columns are joined by interface index; the selected MAC must belong to exactly one interface whose IP equals the printer IP configured in the application.
- The normalized MAC is matched against the existing GLPI native `Printer.uuid` field. The app never writes the UUID or creates a printer; it requires one exact search result and a second exact identity check on the individual printer GET.
- REST V1 discovers the UUID search-option ID dynamically from `listSearchOptions/Printer?raw=true`; no hard-coded search-option ID is used.
- High-Level API V3 requires companion plugin `smnpprinterapi` 1.0.1 and the advertised `printer_lookup_by_uuid_mac` feature. The new authenticated `GET /PrinterTelemetry/Printers?uuid={MAC}` route searches via GLPI's native Printer class and checks readable records. Older V3 plugin versions fail closed without V1 fallback.
- Number serial remains primary when SNMP publishes it. Zebra MAC/UUID is only an alternative when the serial is absent. Model, hostname, IP, Zebra general unique ID and component serials are not used as asset identity.
- Added V1/V3 regression coverage for MAC-to-UUID lookup, exact interface IP selection, UUID search-option discovery, duplicate UUID rejection, individual-read mismatch, missing UUID field and missing V3 feature. The MAC identity flows through the shared synchronization service used by individual, global and scheduled operations.
- No SQLite migration; schema target remains 9. Application version increments from 1.1.33 to 1.1.34. The V3 companion plugin increments from 1.0.0 to 1.0.1.
- All validation uses simulated SNMP/HTTP transports; no live production printer or GLPI write was performed.


## 1.1.33 - 2026-12-03

- Restored progressive per-printer results in the global synchronization panel. Each result is rendered as soon as its committed record is read from SQLite, while the next printer continues processing on the server.
- Replaced dependence on streaming NDJSON through IIS/FastCGI with independent short polling requests to the global-run history. Progress remains incremental even when IIS buffers the long-running synchronization response.
- Preserved one authenticated server-side batch request, sequential printer processing, one shared `glpi-sync.lock` for the complete batch, frozen selected V1/V3 configuration, continue-on-error behavior, and full final SQLite history/report.
- Added migration `009_glpi_bulk_sync_poll_token.php`. A cryptographically random per-run token is stored only as a SHA-256 digest with a unique index; progress polling remains behind login and CSRF validation.
- The global result list once again grows one printer at a time, with individual full details and copy actions available immediately; the final global summary and copy report remain unchanged.
- No per-printer synchronization POSTs, API fallback, GLPI plugin change, credentials reset, or scheduled-task reinstall was introduced.

## 1.1.32 - 2026-12-03

- Added read-only Zebra enterprise MIB detection for `1.3.6.1.4.1.10642`, including model, firmware, Plug-and-Play identity, MIB version, device identifier, a power-module printer-serial candidate, ribbon details and loaded media-roll details when the firmware exposes those OIDs.
- Added Zebra `zbrOdometerTotalLabelCount` collection. Its lifetime label count is retained as `PrinterLog.prints`; it is never converted to pages or inferred as B/W/color. The value collected for the expanded diagnostic is reused by the PrinterLog mapper, avoiding a duplicate SNMP GET.
- Added explicit diagnostic warnings/errors for Zebra enterprise scalar and media-table OIDs that are not published by the printer/community. Ribbon/media levels remain diagnostic-only and are not written into GLPI toner percentage fields.
- Treats `zbrPowerSerialNumber` as a candidate that must be compared with the physical printer label. The Zebra unique ID, MLB serial, printhead serial and component serials are not automatically substituted for the printer/chassis serial used by GLPI's exact-match guard.
- Disabled **Probar SNMP** for inactive printers in the dashboard and skipped disabled controls in the browser event handler. The authenticated diagnostic POST endpoint independently rejects missing or disabled printers (`enabled = 1` is required), preventing direct-request bypasses.
- Added `snmp-zebra-mib-test.php` regression coverage for vendor detection, Zebra counter mapping, avoiding page inference, read-only serial semantics, ribbon/media reads, OID error retention, no duplicate counter GET and inactive-printer restrictions. Extended V1/V3 synchronization regressions to prove the `prints` metric reaches the native PrinterLog write/read-back path in both modes; the unchanged V3 companion route explicitly allows the native `prints` field.
- No SQLite migration; schema target remains 8. No production Zebra device or live GLPI endpoint was accessed by these simulated tests.

## 1.1.31 - 2026-12-03

- Replaced the browser-driven per-printer bulk loop with one server-side batch operation. The server selects every active printer independently of list filters, processes printers sequentially, continues after an individual failure, and holds `storage/glpi-sync.lock` for the entire batch so manual, global, and scheduled runs cannot interleave.
- Snapshots the selected V1/V3 endpoint and credentials after acquiring the batch/scheduled lock and passes that same configuration to every printer. The bulk request sends the API mode displayed in the confirmation dialog; a stale mode is rejected before any printer is processed. No V1/V3 fallback was introduced.
- Added SQLite migration `008_glpi_bulk_sync_history.php` and the `glpi_bulk_sync_runs` table. Full per-printer JSON, progress counters, selected API mode, summary, and final status are persisted while the batch runs.
- Added NDJSON progress events and released the PHP session lock before network work. The UI now shows the printer IP, counter, daily PrinterLog, consumable results and catalog reasons, with expandable raw JSON and individual/global copy controls.
- Removed the 500-character clipping from GLPI synchronization/catalog messages and scheduled-worker exception summaries.
- Added mandatory post-write read-back for `last_pages_counter` (same asset, exact serial and exact counter) and each SNMP-published consumable property in both adapters. A successful HTTP status without matching persisted values now fails verification; duplicate cleanup is confirmed by a final GET after DELETE/PUT.
- Made catalog POST verification mandatory in V1 and V3: manufacturer exact-name/ID read-back, CartridgeItem exact SKU/manufacturer read-back, and exact compatibility relation read-back. A 2xx response without matching persisted state fails closed; ambiguous writes are verified with GET only and are never replayed.
- Added a cross-process `flock` regression that starts a second PHP process and proves it waits until the shared lock is released, plus expanded batch, selected-mode snapshot, catalog read-back and no-message-truncation tests.
- Application version increments from 1.1.30 to 1.1.31 and SQLite schema target from 7 to 8. The existing V3 companion plugin remains unchanged at 1.0.0. No production/live GLPI validation is claimed.

## 1.1.30 - 2026-12-03

- Replaced the browser-native confirmation prompt for **Sincronizar todo a GLPI** with an accessible in-app `<dialog>` that identifies the selected API mode and the number of active printers.
- Removed bulk-result truncation. Each printer now exposes its full summary, every diagnostic check, catalog/model failure reason, an expandable complete JSON response and an individual copy action; the entire global report can also be copied.
- Added transient retry handling for V1 and V3 catalog GET requests (network/HTTP 408, 425, 429, 5xx, and temporary-lock responses). Catalog POST requests are never blindly repeated; after an ambiguous create response, the exact manufacturer/SKU is queried again and reused only when one verifiable match exists.
- Added one shared `storage/glpi-sync.lock` for individual manual, bulk and scheduled synchronization. The automatic worker holds it for the complete scheduled run, preventing overlapping manual/automatic writes against the same SQLite database and GLPI catalog.
- Increased SQLite `busy_timeout` to 60 seconds, apply it before journal-mode inspection, and only set WAL when the database is not already in WAL mode. Each connection uses `synchronous=NORMAL` to avoid unnecessary journal-mode writer contention on every IIS request.
- Kept all changes in the shared sync engine/selected transport so the same behavior is available in both legacy REST V1 and High-Level API V3. Added regressions for modal confirmation, full result rendering, transient catalog retries, lock sharing and scheduled-lock ownership.
- No SQLite schema migration or GLPI plugin update is required. Preserve the existing `storage` directory and `.application-key`.


## 1.1.29 - 2026-12-03

- Corrected automatic synchronization so the scheduled Windows worker uses the currently selected GLPI API mode and all corresponding credentials.
- Centralized the registered-printer SNMP + GLPI synchronization flow; individual manual runs and scheduled runs now share the same code path and feature set.
- Added **Sincronizar todo a GLPI** to process every enabled printer sequentially, independently of the current list filters, with confirmation, per-printer progress/results and an aggregate summary.
- Bulk sync continues after an individual printer fails and records each outcome in the existing GLPI synchronization history.
- Added regression coverage for V1/V3 selected-mode configuration, shared manual/scheduled execution and the bulk synchronization UI.
- No SQLite migration is required.


## 1.1.28 - 2026-12-03

- Corrected the real GLPI V1 deployment case where `/api.php/v1/Printer/{id}/PrinterLog/` returns a valid JSON array but omits `Content-Range`. A first page with fewer than 100 valid rows is now accepted as complete for the requested `range=0-99`, including `[]`, so the first native daily `PrinterLog` row can be created and read back.
- Preserved fail-closed behavior when the response fills all 100 requested slots without `totalcount` or `Content-Range`, because the collection may be truncated. Malformed list entries are not treated as an empty history.
- Added regression tests reproducing both a first V1 sync with no response headers (empty GET → POST → non-empty GET, all without `Content-Range`) and the full-page/no-metadata safety stop.
- No SQLite schema migration, GLPI database modification, or companion plugin update is required for V1.

## 1.1.27 - 2026-12-03

- Fixed the legacy GLPI REST V1 `PrinterLog` first-run failure: child collections return a JSON array and communicate their total through the HTTP `Content-Range` header, not necessarily a JSON `totalcount` property.
- Captures HTTP response headers from cURL and reads collection totals case-insensitively from `Content-Range`, while preserving the V3 companion API's JSON `totalcount` contract.
- An empty `[]` collection is now treated as an empty history only when GLPI confirms a zero total. The synchronizer can create the first daily native `PrinterLog` row; a missing/invalid total or a truncated response still fails closed.
- Added regression coverage for empty and non-empty V1 bare-array responses, the `Content-Range: 0-0/0` first-run case, successful creation/read-back of the first 45,484-page cumulative point, and fail-closed handling when collection metadata is missing.
- No SQLite or GLPI schema migration is required.

## 1.1.26 - 2026-12-03

- Added selectable GLPI synchronization transport: the selected `legacy_v1` or `hl_v3` mode now drives the actual printer synchronization, not only the connection diagnostic. The two modes retain independent endpoints and encrypted credentials. Missing mode settings default to REST V1 so existing installations continue using their current integration until an administrator explicitly selects V3. On upgrades from 1.1.25, a previously saved V3 selection now also controls writes; select V1 before the next run if V3 is not yet configured.
- Implemented OAuth2 Password Grant for High-Level API V3 using the configured OAuth Client, technical account, `api` scope, and Bearer tokens. V3 requests never create or close a legacy V1 session; V1 behavior remains available and unchanged when selected.
- Added the companion GLPI 12.0.3+ plugin `smnpprinterapi` to expose native `PrinterLog`, `Printer_CartridgeInfo`, manufacturer/cartridge-type dropdowns, `CartridgeItem` catalog models, and `CartridgeItem_PrinterModel` compatibility links through authenticated HLAPI V3 routes. The plugin uses GLPI native item classes and permission checks; it performs no direct SQL and creates no physical cartridge stock.
- Extended the native V3 Printer schema with the current `last_pages_counter` field and the CartridgeItem schema with reference, manufacturer and cartridge-type fields. The V3 bridge restricts printer counter updates to `last_pages_counter`; `init_pages_counter` is never returned or accepted for update.
- Added an explicit V3 extension preflight and diagnostic for `/PrinterTelemetry/Status`; V3 synchronization stops with a clear error when the companion plugin is missing or inactive and never silently falls back to V1.
- Corrected the core printer diagnostic endpoint to `/Assets/Printer` and verified API V3 behavior against GLPI 12.0.3 source contracts.
- Added end-to-end simulated V3 tests for OAuth, exact-serial lookup, current counter update, native daily PrinterLog creation and verification, consumable update/create, Canon T03 catalog model creation, manufacturer/type creation, compatibility linking, Bearer-only requests and the no-fallback behavior. Existing V1 regression tests remain passing.
- No SMNP Printer SQLite schema migration is required. GLPI itself receives no schema changes; install/activate the companion plugin only when selecting V3.
- Live OAuth and write verification against the production GLPI server remains required; local tests use a simulated REST service and do not claim production connectivity.

## 1.1.25 - 2026-12-03

- Added daily historical page-counter synchronization to GLPI 12 native `PrinterLog` using legacy REST V1 only; creates with `POST /PrinterLog/` and updates same-day rows with `PUT /PrinterLog/{id}`.
- Reads the GLPI authenticated session clock (`getFullSession.session.glpi_currenttime`) for the record date; if the GLPI-local date cannot be verified, it skips historical writes rather than using the IIS host timezone.
- Reads the nested `PrinterLog` child collection before and after writing, validates explicit `itemtype=Printer` and `items_id`, confirms one row for the date, and verifies each submitted field. Handles concurrent same-day creates idempotently against GLPI's native unique key.
- Adds cumulative SNMP page-counter mapping for generic Printer-MIB plus HP, Canon, Kyocera, Ricoh, Konica Minolta/Sindoh, Xerox, Brother and Pantum sources. Sends only available native fields; never derives B/W or color from total pages or sends daily deltas.
- Detects counter regressions/resets and prevents a lower cumulative history point from being written. Current counter and consumable synchronization, exact serial matching, catalog linkage, duplicate-consumable cleanup and scheduled worker remain intact.
- Added 8+ regression assertions for GLPI-local dates, vendor OID root matching, partial counters, same-day upsert, future-day point creation, counter reset protection, missing identity fields and REST permission failures.
- Documented the native schema limitation: omitted `glpi_printerlogs` integer fields default to zero because GLPI defines them as `NOT NULL DEFAULT 0`; the app omits them from REST payloads but cannot make native GLPI preserve an “unknown” state without changing GLPI itself.

## 1.1.24 - 2026-12-03

- Added a final verification read of each serial-verified printer's native `Printer_CartridgeInfo` collection after telemetry writes to catch historical or eventually-visible duplicate rows.
- Uses GLPI API `DELETE` to remove only extra rows whose normalized property is present in the current valid SNMP snapshot; keeps one canonical row per property and ensures its value matches the latest SNMP percentage before deleting siblings.
- Preserves unrelated properties, consumables not reported in the current poll, separate tray-specific roller labels, and all physical `Cartridge` stock records. Failed/incomplete reads or failed canonical updates prevent unsafe deletion and are reported in the synchronization result.
- Added regression tests covering historical repeated Pick-up Roller, ADF Roller, and ADF Rubber Pad rows, while verifying that unreported toner rows remain untouched.

## 1.1.23 - 2026-12-03

- Preserve Canon imageFORCE tray paper-feeding roller readings (for example, `Tray 1 PaperFeeding Roller Unit`) as distinct native `Printer_CartridgeInfo` properties when Printer-MIB reports them as measurable type-1 supplies.
- Identify Canon toner catalog references T03 and T06 from Printer-MIB supply descriptions and use official Canon Mexico black-toner SKUs 2725C001 (T03) and 3526C001 (T06); contradictory non-black color readings are not cataloged under those black-only SKUs.
- Search GLPI's native `CartridgeItem` catalog and link an existing model to the actual `printermodels_id` already assigned to the serial-verified GLPI printer. Manufacturer matching accepts GLPI's displayed manufacturer name or ID and rejects cross-manufacturer matches.
- Added optional catalog auto-creation for missing Canon manufacturer/model entries and compatibility links. Catalog lookup/link is enabled by default; auto-creation is disabled by default and configurable in GLPI settings.
- Keep physical `Cartridge` stock separate: no cartridge units are created, installed, consumed, or adjusted. No compatibility is invented if the GLPI printer has no model assigned.
- Preserve exact-serial verification and add regression coverage for Canon T03/T06, Canon imageFORCE paper-feeding rollers, catalog matching, color matching, compatibility linking, and stock non-mutation.

## 1.1.22 - 2026-12-03

- Recognize measurable Printer-MIB generic (`other`, type 1) supplies when the device provides a known description for transfer rollers, pickup rollers, ADF rollers, ADF rubber pads, fuser units, or separation pads.
- Send transfer rollers through GLPI's native `transferkit` property; preserve distinct ADF and pickup components as readable properties in GLPI's native `Printer_CartridgeInfo` inventory table instead of dropping them or incorrectly merging them into one maintenance-kit value.
- Keep strict supply-class and percentage validation; unsupported or unknown readings are still omitted rather than converted to zero.

## 1.1.21 - 2026-12-03

- Expanded GLPI synchronization from toner-only to supported native printer consumables: colored CMYK/light toner and cartridges, OPC photoconductors, generic developers, waste receptacles, fuser kits, transfer units, cleaning/maintenance supplies, and staples.
- Added Printer-MIB `prtMarkerSuppliesColorantIndex` and `prtMarkerColorantValue` reads so CMYK/light/dark colorants can be mapped by their standard color table; localized supply descriptions remain the fallback.
- Validated supply type and class together, distinguishing consumed supplies from refillable/waste receptacles; unknown, unavailable, negative, ambiguous, or non-comparable levels are skipped instead of becoming 0%.
- Kept GLPI exact-serial verification, monotonic page-counter behavior, native `Printer_CartridgeInfo` writes, and non-deletion of existing consumables. No SQLite schema migration is required.
- Updated synchronization diagnostics and UI wording to show all consumables, and added regression coverage for fusor, OPC, developer, transfer, cleaning, maintenance grouping, waste, CMYK colorants, and actual 0% values.

## 1.1.20 - 2026-12-03

- Fixed the Windows Task Scheduler installer for Windows PowerShell 5.1: PHP CLI diagnostics written to `stderr` (including the SNMP MIB search-path message) no longer abort extension detection when PHP exits successfully.
- Preserved real failure detection through the PHP process exit code and the required `pdo_sqlite`, `snmp`, `curl`, and `mbstring` module checks.

## 1.1.19 - 2026-12-03

- Added configurable automatic GLPI synchronization for all enabled printers.
- Added a CLI-only worker, Windows Task Scheduler install/uninstall scripts, and non-overlapping execution lock.
- Added configurable intervals (15 minutes to 24 hours), per-printer synchronization results, and automatic cycle history.
- Reused the existing exact-serial GLPI verification and restricted write policy.
- Added SQLite migration 007 for automatic run history.

## 1.1.18 — 2026-12-02

- Added an explicit manual **Sincronizar GLPI** action per active printer and in the SNMP diagnostic dialog. It always uses the printer's assigned SNMP profile, never a temporary diagnostic override.
- GLPI matching now searches `Printer` by the serial-number search option using the API `equals` operator, requires exactly one exact string match, and verifies the individual Printer record serial again before any write. No printer is created when no exact match exists or when the serial is duplicated/mismatched.
- Updates only `last_pages_counter` when Printer-MIB provides an impressions/sheets counter and the SNMP value is not lower than GLPI's current value. The payload never contains `init_pages_counter` or other printer fields.
- Updates/adds GLPI's native `Printer_CartridgeInfo` toner properties for supported toner types and known color labels. Does not delete existing consumable rows, does not turn unknown levels into 0%, and preserves an actual reported 0% value.
- Added a separate `glpi_sync_runs` SQLite history table (migration `006`) recording UTC time, outcome, verified serial, GLPI item ID, and write resources/fields/values without storing credentials. The latest 20 attempts are visible in GLPI settings.
- Documented that synchronization always uses the separately configured legacy REST API v1 endpoint and User Token, regardless of the diagnostic API mode.
- Added transport-injected regression tests for exact/duplicate/missing serials, serial re-verification, restricted write payloads, counter monotonicity, toner mapping, and unknown/zero supply values.

## 1.1.17 - 2026-12-02

- Added an independent action to remove only the optional GLPI legacy App-Token while preserving the User Token and OAuth credentials.
- Added a dedicated diagnosis for `ERROR_WRONG_APP_TOKEN_PARAMETER`; it now explains that GLPI rejected the supplied App-Token and does not incorrectly imply that the User Token is invalid.
- Kept the App-Token optional: when removed, no `App-Token` header is sent to the legacy API.
- Added regression coverage for invalid App-Token responses and credential redaction.


## 1.1.16

- Added a shared Windows CA bundle location at `C:\ProgramData\CYAlimentos\certs\cacert.pem`, independent of the installed PHP version.
- Outbound GLPI HTTPS requests now set `CURLOPT_CAINFO` when the shared PEM bundle exists and is readable by the IIS worker process. TLS peer and hostname verification remain enabled.
- Added optional `CYALIMENTOS_CA_BUNDLE` environment-variable override for deployments using a different shared path.
- Added a GLPI diagnostic check reporting whether the configured CA bundle is present/readable and whether it will be passed to cURL.
- Documented the official cURL/Mozilla CA bundle download and the limitation for private/self-signed GLPI certificates. No SQLite schema migration is required.

## 1.1.15

- Clarified toner percentage semantics: when Printer-MIB reports supply unit `19` (percent), the application preserves and labels the exact value returned by SNMP (for example, `96% · SNMP`) rather than presenting it as a calculated conversion. Other units continue to derive a percentage from `level / maxCapacity × 100` when capacity is valid.
- Added percentage source/method details to each consumable and retained the raw OID values for auditability.
- Added a model-specific note for Canon imageFORCE 1643P explaining that Canon's displayed remaining-toner indicator is guidance and may differ from the actual level; the application does not silently round or alter the SNMP value to match the visual gauge.
- Added regression tests for the reported `96 / 100 / percent(19)` reading and model-specific manufacturer note. No SQLite schema migration is required.

## 1.1.14

- Separated GLPI High-Level API v3 and legacy API v1 base URLs into independent settings (`glpi_hl_api_base` and `glpi_legacy_api_base`). Each URL can now use a different host, installation path, or endpoint without overwriting the other when switching API modes.
- Added mode-specific canonical URL handling: High-Level API v3 stores `/api.php/v3.0`; legacy API supports GLPI 12 `/api.php/v1` and older `/apirest.php` endpoints.
- Updated GLPI diagnostics to use only the URL configured for the selected API mode. The OAuth token endpoint is derived from the v3 base (`/api.php/token`); legacy session and Printer requests are made under the independently stored legacy base.
- Added an automatic compatibility upgrade from the previous shared `glpi_api_base` setting. Existing installations seed both new fields from the former URL, then store and edit them independently without changing credentials or SQLite schema.
- Updated settings UI with separate URL fields, retained both values when switching modes, and allowed either endpoint to be configured independently even if the other mode is currently selected.
- Added regression tests for different hosts and endpoint paths, mode-specific URL normalization, and API request routing. No SQLite schema migration is required.

## 1.1.13

- Fixed GLPI API base URL editing: the setting now accepts the GLPI site root, `/api.php`, and versioned URLs such as `/api.php/v3.0`, and stores one canonical `/api.php` entrypoint.
- Automatically repairs previously saved malformed URLs such as `/api.php/v3.0/api.php` when the configuration page loads.
- Blank URL submissions no longer erase a previously saved GLPI API base URL.
- Pinned GLPI 12 High-Level API printer reads to `/api.php/v3.0/Asset/Printer`; the OAuth password-grant token endpoint remains `/api.php/token` as documented by GLPI.
- Added GLPI URL normalization and route regression coverage. No SQLite schema migration is required.

## 1.1.12

- Fixed diagnostic asset cache invalidation: CSS and JavaScript URLs now use `APP_VERSION` dynamically instead of a stale hard-coded `1.1.10`, ensuring browsers load the copy-button and diagnostic fixes after upgrades.
- Hardened diagnostic clipboard handling against synchronous `SecurityError` exceptions from `navigator.clipboard.writeText()`, invalid clipboard return values, promise rejections, and plain-HTTP IIS contexts.
- Added a second explicit **Copiar texto** action in the manual fallback; if automatic copying is blocked, the full JSON remains visible and selected for Ctrl+C.
- The copy action reports success only after a clipboard API promise resolves or `document.execCommand('copy')` returns true.
- Updated SNMP profile/diagnostic terminology to **SNMP v2 / v2c (comunidad)** and removed the unsupported assumption that the reported Canon models cannot use v2c. The diagnostic now acknowledges the printer-interface evidence and guides checks for the enabled v2 setting, exact community, read-only MIB permission, and UDP 161 access.
- No SQLite schema migration is required.

## 1.1.11

- Updated the GLPI High-Level API integration from the old pinned V2 route to GLPI 12 High-Level API v3 (`/api.php/v3/Asset/Printer`) while retaining OAuth2 Password Grant and the `api` scope required by the High-Level API.
- Added a selectable legacy REST API v1 mode (`/api.php/v1/`) that GLPI routes to its low-level REST controller. It authenticates with the GLPI personal User Token and an optional App-Token, without OAuth2; obtains a Session-Token, performs a read-only Printer collection request, and attempts to close the session afterward.
- Added encrypted-at-rest storage for legacy User Token and App-Token using the existing Sodium/AES-256-GCM secret handling; the credentials are never returned to the browser or included in diagnostics.
- Added mode-specific configuration guidance, saved-credential indicators, mode-aware validation, and diagnostic labels. Existing OAuth credentials and URLs are preserved; the default for existing installations is High-Level API v3.
- No SQLite schema migration is required because integration settings are stored in the existing `app_settings` key/value table.
- Added transport-injected tests for High-Level API v3 OAuth flow, legacy v1 User Token flow, optional App-Token behavior, session cleanup, and secret redaction. Corrected dashboard GLPI integration status rendering to use the loaded integration configuration.

## 1.1.10

- Fixed diagnostic copying for both HTTPS and plain HTTP deployments. The legacy clipboard fallback now focuses and selects its textarea synchronously during the user click; if browser permissions still block copying, the complete JSON payload is displayed in a selectable textarea with explicit Ctrl+C/Cmd+C instructions.
- Added visible, accessible copy status feedback so a click no longer appears to do nothing or report success without confirmation.
- Expanded diagnostic connection metadata with the effective PHP SNMP version constant/name, PHP and SNMP-extension runtime versions, and safe credential metadata (type, configured state and byte length only; the actual community/passphrases are never included).
- Added an explicit v2c timeout interpretation check. It distinguishes the successful selection of `SNMP::VERSION_2C` from the remote agent's lack of response and guides comparison of model support and read-only community without exposing credentials. When an alternate v1/v2c profile is tested, the diagnostic also reports whether its community matches the printer's assigned profile (only a boolean result; no secret is returned).
- Added regression tests using a fake SNMP agent to verify that v2c reaches the PHP constructor with `SNMP::VERSION_2C`, the expected target/port, timeout, retry count, and community while never returning the community in diagnostic output; simulated timeouts also verify the protocol-specific explanation. Fixed an undefined Printer-MIB unit-error variable found by the diagnostic test.
- No database schema change or migration is required.


## 1.1.9

- Completed the SNMPv3 session setup through a single validated path using the seven-argument `SNMP::setSecurity()` API.
- Added optional per-profile Context Name and Context Engine ID fields. Both values are persisted and passed to Net-SNMP; leaving them blank preserves the default context discovery behavior.
- Added SHA256/SHA512 authentication and DES, AES/AES128, AES192/AES192C, and AES256/AES256C privacy selections, with runtime compatibility still dependent on the installed Net-SNMP build.
- Restricted SNMPv3 USM Security Name to 32 bytes and validates passphrase requirements for each security level.
- Improved `setSecurity()` failure reporting by preserving PHP/Net-SNMP error details without exposing authentication or privacy passphrases.
- Added SQLite migration 005 for SNMPv3 context fields without changing existing profile secrets or printer assignments.
- Added automated tests for noAuthNoPriv, authNoPriv, authPriv, context propagation, supported algorithm names, invalid configurations, and Net-SNMP setup failures.

## 1.1.8

- Fixed SNMP profile editing: the selected profile was fetched by the request controller but not passed into the dashboard renderer, so the editor always received `null` and appeared empty.
- Preserves the profile edit context after saving or validation errors, and rejects malformed profile IDs rather than silently treating an edit as a new profile.
- Keeps authentication/community secrets out of form values while clearly indicating which credentials are already stored and will be preserved when left blank.
- Fixed the configuration-page "test profile" action: it now sends the selected saved profile ID and tests that profile against the selected printer without changing the printer's assigned profile.
- Disabled profile testing for a new unsaved profile and explains that it must be saved first.
- Confirms SNMP v2c maps to PHP `SNMP::VERSION_2C`; retains separate v1, v2c, and v3 profile handling and exposes the actual protocol constant in diagnostics.
- No database schema change or migration is required.

## 1.1.7

- Added a **Copy all diagnostic data** action that copies the complete diagnostic response as readable JSON, including PHP-local timestamp, connection parameters, checks, Net-SNMP errors, device details, consumable raw values, and OIDs; communities and passwords are never included.
- Clears the previous SNMP result immediately when the selected printer changes and ignores late responses belonging to a printer that is no longer selected.
- Fixed the root cause of the malformed Printer-MIB indexes: `SNMP::walk()` now returns suffix keys, and the parser normalizes existing textual `iso.3.6...` OIDs while rejecting unrelated full OIDs as indexes. This repairs joins across supply class, type, description, unit, maximum-capacity, and level columns, as well as the counter/unit tables.
- Completed standard Printer-MIB supply-unit mappings, including `19 = percent`, `18 = items`, `8 = sheets`, and `7 = impressions`. When unit `19` is reported, the level is interpreted directly as a percentage even if the agent omits maximum capacity.
- Made protocol selection explicit for SNMP v1, v2c, and v3. SNMP v2c maps to PHP's `SNMP::VERSION_2C` constant; the diagnostic payload includes destination, port, timeout, retries, and probe errors to distinguish unsupported protocol/configuration from application errors.
- Added local tests for full numeric OIDs, textual `iso` OIDs, suffix-only walk keys, supply-unit enums, Canon-like consumable table joins, and SNMP version constant mapping.
- No database schema change or migration is required.


## 1.1.6

- Reworked Printer-MIB consumable discovery to merge rows from class, type, description, unit, maximum capacity, and current level columns; a row is no longer discarded when the description column is absent.
- Preserves and displays the exact SNMP values returned for consumable level and maximum capacity, including the standardized negative sentinel values (`-1`, `-2`, `-3`) and their meanings. Percentages are calculated only when both values are valid non-negative integers and maximum capacity is greater than zero.
- Displays the supply measurement unit, class, table index, and the queried OIDs so the next diagnostic can distinguish a firmware limitation from an application parsing issue.
- Reports Net-SNMP errors for each consumables table column instead of hiding failed walks.
- Reads `prtMarkerCounterUnit` alongside `prtMarkerLifeCount` and displays the cumulative marker count with the unit the printer reports (for example, sheets or impressions).
- Renamed the ambiguous “Contador de vida” / “Contadores de vida” label to “Contador acumulado”.
- No database schema change or migration is required.

## 1.1.5

- Fixed the PHP SNMP destination format: IPv4 now uses `address:port` and IPv6 uses `[address]:port`, as required by `SNMP::__construct()`; the invalid `udp:`/`udp6:` prefixes are no longer passed to PHP.
- Preserved the configured SNMP version, port, community and timeout/retry settings.
- Captures Net-SNMP error codes and messages in the diagnostic instead of silently converting every exception into an empty response.
- Probes Printer-MIB serial-number and printer-name tables even when the MIB-II system group does not respond.
- Treats a valid SNMP error response (such as an OID outside the community MIB view) as proof that the agent answered, instead of misreporting it as a timeout.
- Shows the actual destination string used for the SNMP query when the basic probes fail.


## 1.1.4

- Displays all application, migration, release-history, SNMP and GLPI diagnostic timestamps in the PHP-configured local timezone (`date.timezone`).
- Converts existing UTC timestamps from SQLite at presentation time, preserving historical records and avoiding a database migration.
- Shows the active PHP timezone identifier in the application information panel.

## 1.1.3

- Added versioned SQLite migrations in `database/migrations` with an `app_migrations` ledger and `PRAGMA user_version` tracking.
- Detects and applies pending migrations automatically on every application entry before login, setup, or dashboard queries.
- Runs each migration in an SQLite `BEGIN IMMEDIATE` transaction so concurrent IIS requests cannot apply the same migration twice.
- Preserves existing printer records, SNMP profiles, encrypted credentials, diagnostic history, users, and the application encryption key.
- Added downgrade protection when the database schema is newer than the application code.
- Added a configuration-panel system information section showing application version, schema version, PHP/SQLite runtime, applied migration count, latest migration, duration, and full migration history.
- Added application release history, recording the first database-observed date for each deployed application version.
- Added migration checksum-drift detection; already-applied migrations are never silently re-executed or rewritten.

## 1.1.2

- Replaced the single global SNMP configuration with reusable, named SNMP profiles.
- Added per-printer SNMP profile assignment so different devices can use different versions and credentials simultaneously.
- Added SNMP v3 support with `noAuthNoPriv`, `authNoPriv`, and `authPriv` security levels.
- Added SNMPv3 security name, authentication protocol/passphrase, privacy protocol/passphrase, and supported SHA/AES options.
- Encrypted SNMPv1/v2c communities and SNMPv3 authentication/privacy passphrases at rest.
- Added safeguards against deleting profiles that are assigned to printers and against replacing the application encryption key while encrypted credentials exist.
- Added automatic migration of the former global SNMP settings into a profile and assigned it to existing printers.
- Updated the SNMP diagnostic to use the profile assigned to the selected printer.
- Kept the GLPI High-Level API V2 diagnostics, SQLite catalog, IIS deployment model, and light/dark/system themes.
- Diagnostics remain read-only; scheduled polling and telemetry writes are not enabled yet.

## 1.1.1

- Added SNMP v1/v2c connection settings (read-only community, UDP port, timeout and retries).
- Added GLPI High-Level API V2 OAuth2 configuration with encrypted client secret and service-user password.
- Added read-only SNMP and GLPI API diagnostics in accessible, theme-aware modals.
- Uses the documented High-Level API collection route `/v2/Asset/{itemtype}` for the Printer read test.
- Added per-printer SNMP diagnostic shortcut and local diagnostic history in SQLite.
- Added automatic SQLite schema creation for settings and diagnostic history.
- Kept the existing printer catalog, account security, and light/dark/system themes.
- No automatic collection or telemetry writes to GLPI are enabled in this version.

## 1.1.0

- Added light, dark and system theme selection.
- Preserved the SQLite printer catalog and IIS deployment model.
