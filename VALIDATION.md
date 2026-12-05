# SMNP Printer 1.1.55 — Validación local

**Aplicación:** 1.1.55  
**Integración GLPI:** REST API V1 exclusivamente  
**Plugin GLPI:** ninguno incluido ni requerido  
**Runtime disponible:** PHP 8.4.24 CLI; Node.js 22.16.0  
**Esquema SQLite:** 11 (migración 011 para estado local de tickets por impresora inaccesible)

## Resultado

- Se ejecutaron 27 scripts de prueba PHP: **25 terminaron correctamente** y **2 se omitieron por falta de `PDO_SQLite`**. La prueba de alertas de consumibles terminó con sus comprobaciones estáticas aprobadas, pero omitió sus escenarios dinámicos SQLite. No hubo pruebas fallidas.
- Se añadió `tests/glpi-unreachable-alerts-test.php`, con 29 aserciones estáticas sobre el umbral, el uso exclusivo de fallos SNMP sin respuesta, la recuperación del ID GLPI de una sincronización exitosa anterior, la verificación del activo `Printer`, la creación del ticket y su relación `Item_Ticket`, la protección contra duplicados, la migración y los estados de interfaz.
- La sincronización de impresoras GLPI V1 pasó 230 aserciones. Las pruebas específicas de GLPI validaron los contratos V1, la configuración/migración, el manejo del App-Token, la sincronización automática y global, el seguimiento de lotes y los bloqueos compartidos.
- **43 archivos PHP** pasaron `php -l` sin errores.
- `node --check public/assets/app.js` y `tests/diagnostic-copy-test.js` pasaron.
- Se verificó que el paquete no contiene el plugin GLPI, el adaptador `PrinterTelemetry`, rutas de ejecución High-Level API V3 ni autenticación OAuth2. Las referencias de migración solo sirven para convertir una configuración anterior y eliminar credenciales obsoletas; `api_mode` se conserva únicamente para leer el historial existente y registrar nuevas ejecuciones como `legacy_v1`.
- La interfaz no menciona una versión específica de GLPI. Los controles checkbox tienen tamaño fijo y alineación horizontal; el estado de conexión distingue `Falta URL`, `Falta User Token`, `Sin probar`, `Conectado` y `Revisar conexión`. Al guardar ajustes se invalida el diagnóstico anterior hasta hacer una nueva prueba mediante un ID de referencia, y los resultados históricos de V3 tampoco se consideran pruebas de V1.
- Los tickets por falta de respuesta SNMP están desactivados por defecto y usan un umbral de tres sincronizaciones consecutivas, configurable entre 1 y 20. La asociación se toma de una sincronización V1 exitosa anterior y se verifica antes de crear un ticket.

## Escenarios omitidos / límites del entorno

- `tests/glpi-sync-config-test.php` y `tests/snmp-v3-migration-test.php` se omitieron porque requieren `PDO_SQLite`. `tests/glpi-consumable-alerts-test.php` ejecutó sus siete comprobaciones estáticas, pero no sus escenarios dinámicos SQLite. El runtime de esta validación no tiene cargado ese driver.
- No se realizaron escrituras contra la instancia GLPI productiva ni consultas SNMP a impresoras físicas. Debe verificarse en el servidor del usuario con una impresora no crítica.
- La prueba del nuevo flujo de tickets es estática en este entorno, no una simulación HTTP contra GLPI ni una prueba transaccional SQLite. Se recomienda probarla primero con el checkbox desactivado y después con una impresora de laboratorio ya sincronizada correctamente, usando un umbral de 3.

## Seguridad y conservación de datos

- El ticket se crea solo después de una sincronización GLPI anterior correcta que haya conservado el ID del activo `Printer`; antes de crear, el programa vuelve a consultar `GET /Printer/{id}`. El ticket se enlaza mediante `POST /Item_Ticket/`.
- Si no existe una asociación verificada, no se crea un ticket huérfano. Si la respuesta de creación es ambigua, no se repite automáticamente el `POST`; si solo falla la relación `Item_Ticket`, se reintenta el vínculo sin generar otro ticket.
- Un timeout SNMP puede deberse a que el equipo está apagado, pero también a credenciales SNMP incorrectas, filtrado UDP/161 o pérdida temporal de red. El programa no puede distinguir automáticamente todas esas causas.
- Los históricos `PrinterLog`, contadores, consumibles y catálogo nativo de GLPI no se eliminan ni reescriben al retirar el plugin anterior.
- El ZIP no contiene base de datos, `storage/.application-key`, credenciales ni secretos locales. Durante el despliegue debe conservarse el directorio `storage` existente.


## SMNP Printer 1.1.58 validation update

- Application version: 1.1.58. SQLite schema target: 11; no new migration.
- Added a dedicated GLPI REST API V1 session-lifecycle regression test covering the five session-managed entry points, token capture before response validation, cleanup for the previous-ticket status lookup, and reuse of the primary sync session for consumable alerts.
- Added navigation/icon regression coverage for Home placement, non-clickable branding, SVG helper/styles, and preservation of icons when JavaScript changes button labels.
- Local preparation previously passed the PHP syntax check, JavaScript syntax check, session-lifecycle assertions, navigation/icon assertions, and ZIP integrity/content checks. Full PHP/SNMP suite and packaging are to be confirmed by the GitHub Actions run attached to the release PR.
- Added HTTP/HTTPS GLPI V1 regression coverage, including a private IPv4 endpoint under the `/glpi` installation prefix, the HTTP transport warning, and rejection of unsupported schemes.
- GitHub Actions passed on the final 1.1.58 commit: PHP 8.6 full regression suite, mocked SNMP regression suite, Node.js JavaScript checks and ZIP/repository hygiene.
- No live GLPI server, IIS deployment, or physical printer test is claimed by these source-level checks.
