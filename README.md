# SMNP Printer

**Supervisión centralizada de impresoras de red e integración con GLPI.**

SMNP Printer es una plataforma web para inventariar, supervisar y diagnosticar impresoras de red mediante SNMP, y llevar sus métricas operativas a GLPI utilizando sus recursos nativos. Reúne en una sola consola la identificación de equipos, lectura de contadores y consumibles, análisis de información específica de fabricantes, historial de diagnósticos y automatización de sincronizaciones y alertas.

Está pensada para organizaciones que administran flotas de impresoras de distintos fabricantes y necesitan visibilidad de su estado y consumibles sin desplegar un agente en cada equipo ni instalar un plugin adicional en GLPI. La aplicación consulta las impresoras en modo de solo lectura y deja que GLPI continúe siendo el sistema de inventario y la interfaz de consulta de sus gráficas nativas.

**Propuesta de valor**

- **Visibilidad de la flota:** concentra la información SNMP de impresoras de distintos fabricantes en una consola administrativa.
- **Métricas útiles:** organiza contadores, consumibles, identidad del dispositivo y datos de red, respetando la semántica publicada por cada firmware.
- **Integración nativa con GLPI:** actualiza activos de impresora, históricos y consumibles mediante la API REST V1, sin modificar el núcleo ni requerir plugins adicionales.
- **Automatización operativa:** permite sincronizaciones individuales, globales y programadas, además de alertas configurables para consumibles bajos y pérdida de comunicación SNMP.
- **Control y trazabilidad:** conserva diagnósticos e historial, verifica la identidad de los activos antes de escribir y protege las credenciales almacenadas.

**Plataforma:** aplicación web PHP para Windows Server, IIS y FastCGI, con SQLite local.  
**Integración:** GLPI REST API V1 y objetos nativos de GLPI.  
**Operación SNMP:** consultas de solo lectura; no modifica la configuración de las impresoras.

Este README describe el producto y su funcionamiento actual. Los cambios específicos de cada entrega se documentan en [CHANGELOG.md](CHANGELOG.md); las instrucciones para preparar una entrega y su estado de pruebas están en [HANDOFF.md](HANDOFF.md) y [VALIDATION.md](VALIDATION.md).

## Qué resuelve

La aplicación mantiene un registro operativo de las impresoras y permite consultar, desde un solo lugar, qué equipos responden por SNMP, qué información publica cada firmware, cuáles son sus contadores y qué consumibles pueden medirse. Cuando se configura GLPI, utiliza esa información para actualizar los activos de impresora que ya existen en GLPI.

SMNP Printer no sustituye al inventario de GLPI ni crea un inventario paralelo de activos en GLPI. Su base SQLite conserva la configuración local, los perfiles SNMP, el historial de diagnósticos y de sincronización, y el estado necesario para coordinar automatizaciones.

## Funciones principales

### Inventario local de impresoras

- Registrar, editar, activar, desactivar y eliminar impresoras administradas por la aplicación.
- Guardar nombre, dirección IP, ubicación y observaciones.
- Aceptar direcciones IPv4 e IPv6 y evitar registros duplicados de una misma IP.
- Buscar por nombre, IP o ubicación.
- Asignar a cada impresora su propio perfil SNMP.

### Perfiles SNMP

Se pueden definir varios perfiles y reutilizarlos entre impresoras. Cada perfil conserva los parámetros de conexión y sus secretos cifrados.

- **SNMPv1 y SNMPv2c:** comunidad de solo lectura, puerto UDP, timeout y reintentos.
- **SNMPv3:** usuario USM, nivel `noAuthNoPriv`, `authNoPriv` o `authPriv`, protocolos de autenticación y privacidad disponibles en la compilación Net-SNMP, y contexto opcional.
- Probar un perfil guardado contra una impresora sin cambiar el perfil que tiene asignado.
- Diagnosticar conectividad y mostrar los valores originales, OID y errores disponibles sin revelar comunidades ni frases secretas.

Las pruebas SNMP son de solo lectura. La aplicación utiliza operaciones GET/WALK y no ejecuta SNMP SET, cambios de configuración ni reinicios en las impresoras.

### Lectura y análisis de impresoras

La aplicación consulta Printer-MIB y, cuando el fabricante y el equipo lo permiten, MIB empresariales complementarias. Puede presentar información como:

- Identidad publicada por el equipo: fabricante, modelo, descripción, nombre, número de serie y `sysObjectID`.
- Contador acumulado y unidad informada por el dispositivo.
- Contadores de páginas, impresiones, copias, escaneos, fax, color, blanco y negro y dúplex, únicamente cuando existe una métrica con semántica identificable.
- Consumibles: descripción, tipo, color, nivel, capacidad, porcentaje y unidad cuando el firmware publica datos suficientes.
- Información de red e interfaces, incluidas relaciones IP/MAC cuando las tablas SNMP permiten asociarlas inequívocamente.
- Diagnósticos específicos para familias de Canon, HP, Samsung, Xerox, Lexmark, Zebra, Brother, Kyocera, Ricoh, Konica Minolta, Sharp, Epson, OKI y Pantum, según los OID que publique cada modelo y firmware.

La disponibilidad no es idéntica entre fabricantes ni entre modelos de una misma marca. Un dato que el firmware no publique, que la comunidad no permita leer o que llegue como desconocido no se inventa ni se transforma en cero. Los estados negativos especiales de Printer-MIB no se interpretan como cantidades o porcentajes.

Las métricas propietarias se mantienen separadas cuando representan funciones distintas. No se suman contadores que puedan solaparse, ni se convierten automáticamente escaneos, ciclos de mantenimiento, tambores o fusores en páginas impresas.

### Integración con GLPI

La comunicación se realiza exclusivamente mediante **GLPI REST API V1**. La URL suele terminar en `/api.php/v1`; en instalaciones que conservan la ruta heredada puede utilizarse `/apirest.php`. La autenticación utiliza un User Token y un App-Token opcional, según la configuración del servidor.

SMNP Printer trabaja con objetos y recursos nativos:

| Objeto de GLPI | Uso |
|---|---|
| `Printer` | Identificar y verificar el activo existente; actualizar `last_pages_counter` cuando corresponde. |
| `PrinterLog` | Crear o actualizar el punto histórico diario de contadores acumulados. |
| `Printer_CartridgeInfo` | Sincronizar las propiedades de consumibles mostradas en la pestaña Cartuchos. |
| `Manufacturer`, `CartridgeItem` y compatibilidades | Consultar el catálogo de modelos de cartucho y gestionar altas identificables cuando se habilita la opción correspondiente. |
| `Ticket` y `Item_Ticket` | Crear, leer y actualizar tickets automáticos; crear relaciones con el activo de impresora. |

#### Cómo identifica el activo

1. El número de serie leído por SNMP es la identidad principal.
2. Si el equipo no publica un número de serie válido, puede utilizarse una MAC como alternativa únicamente cuando SNMP permite asociarla a una interfaz cuya IP coincide exactamente con la IP registrada en SMNP Printer.
3. Esa MAC se compara con el campo nativo `Printer.uuid` de GLPI. No se escribe ni modifica el UUID automáticamente.
4. La búsqueda debe devolver un único activo y la aplicación vuelve a leerlo individualmente para verificar la identidad antes de modificar datos.

Si no hay coincidencia única y verificable, la sincronización detiene las escrituras para ese activo. SMNP Printer no crea impresoras GLPI ni cambia automáticamente su serie, UUID, nombre, IP, modelo, fabricante, ubicación o estado.

#### Contadores e históricos

- Actualiza `Printer.last_pages_counter` con un contador acumulado cuya unidad y semántica puedan verificarse.
- Crea o actualiza un punto diario en `PrinterLog` usando la fecha de GLPI, no la fecha local de IIS.
- Conserva separados los contadores de total, B/N, color, impresiones, copias, escaneos, fax y dúplex cuando el equipo los informa con significado conocido.
- Protege contra regresiones de contadores, identidades ambiguas y duplicados.
- Vuelve a consultar los valores escritos para comprobar que GLPI guardó el resultado esperado.

Los valores históricos enviados son acumulados, no diferencias calculadas por SMNP Printer. La interpretación visual final corresponde a las gráficas nativas de GLPI.

#### Consumibles y catálogo

Los niveles medibles se sincronizan en `Printer_CartridgeInfo`. Los porcentajes solo se envían cuando están reportados como porcentaje o se pueden calcular con una unidad y capacidad válidas. Estados como vacío, desconocido o cantidades sin unidad fiable se conservan como información textual cuando es apropiado; no se convierten en porcentajes ficticios.

La aplicación puede consultar modelos de cartucho y sus compatibilidades en el catálogo nativo de GLPI. La búsqueda y vinculación de modelos está habilitada por defecto; la creación automática está desactivada por defecto y se limita a referencias Canon que el equipo publique con datos suficientes (por ejemplo, T03/T06). Esta función administra modelos y compatibilidades, no unidades físicas de cartucho: no instala cartuchos, no descuenta existencias y no modifica stock.

#### Gráficas nativas

SMNP Printer alimenta `Printer` y `PrinterLog`; GLPI muestra sus gráficas, series, filtros de periodo, distribución dinámica y comparación. No se instala un plugin, no se modifican archivos del núcleo y no se inyecta una interfaz de gráficas propia en GLPI.

### Automatización de sincronización

La sincronización individual, global y programada utiliza el mismo servicio y las mismas reglas de identidad y verificación.

- **Individual:** ejecutar la sincronización desde una impresora o su diagnóstico.
- **Global:** procesar todas las impresoras activas, aunque el listado esté filtrado. Los resultados se registran por equipo y se presentan progresivamente; un error individual no detiene el resto del lote.
- **Programada:** una tarea de Windows ejecuta el worker CLI. La frecuencia se configura en la aplicación; la tarea comprueba cada minuto si ya corresponde ejecutar el siguiente ciclo. Solo procesa impresoras activas.
- **Bloqueos compartidos:** las ejecuciones manuales, globales y programadas se serializan para evitar escrituras simultáneas sobre la misma información.

Los resultados y diagnósticos recientes se guardan en SQLite para consulta desde la aplicación.

### Tickets automáticos

Las automatizaciones son opcionales y están desactivadas por defecto. Se evalúan durante las sincronizaciones existentes; no crean un sondeo SNMP independiente.

**Alertas de consumibles**

- Umbral de activación predeterminado: 15% de vida restante; configurable entre 1% y 99% desde Configuración → GLPI.
- Umbral de recuperación predeterminado: 25% de vida restante; configurable entre 1% y 100%, siempre por encima del umbral de activación. Un umbral de activación del 99% puede utilizar recuperación al 100%.
- Para depósitos cuyo nivel representa espacio libre restante (clase 4 de Printer-MIB), se aplica la misma regla sobre espacio disponible: con un umbral de 15%, la alerta aparece cuando queda 15% o menos (equivalente a 85% o más de llenado).
- Se evita generar tickets repetidos para el mismo episodio. La alerta se rearma cuando el consumible alcanza el umbral de recuperación configurado.
- Cada impresora tiene en el listado principal una casilla independiente para permitir o impedir la creación automática de tickets por consumibles. Está activada por defecto, incluidas las impresoras ya registradas al actualizar la aplicación.
- Desactivar la casilla no detiene SNMP ni la sincronización de contador, PrinterLog o niveles de consumibles en GLPI. El sistema sigue registrando el estado del consumible y su recuperación, pero no crea nuevos tickets para esa impresora. Esta casilla no deshabilita la recuperación ni el cierre de un ticket existente; para evitar cierres automáticos durante mantenimiento, pausa la tarea programada o desactiva temporalmente las alertas globales de consumibles. Si se vuelve a activar mientras el consumible continúa bajo el umbral, se puede generar el ticket del episodio vigente. La preferencia se vuelve a leer desde SQLite al comenzar cada impresora, por lo que un cambio durante una sincronización global o programada se respeta en las impresoras que aún no inician.
- Si una asociación falla después de crear el ticket, se puede reintentar el vínculo sin crear otro ticket.
- Cuando el nivel alcanza la recuperación configurada, se cierra el ticket GLPI registrado para ese episodio. Las filas históricas `recovered` con ID de ticket se revisan cuando la lectura SNMP actual alcanza el umbral de recuperación; con valores predeterminados (alerta 15% / recuperación 25%), una lectura de 20% no inicia esa revisión. Antes de cerrar, GLPI debe confirmar la relación exacta `Item_Ticket` con la impresora actualmente asignada.
- **Preparación obligatoria del despliegue:** antes de actualizar, pausa la tarea programada de sincronización GLPI o desactiva temporalmente las alertas de consumibles en Configuración → GLPI. Revisa los tickets históricos que podrían cerrarse; después del despliegue, vuelve a habilitar la sincronización y/o las alertas según corresponda. La casilla por impresora controla la creación de tickets nuevos, pero no impide el cierre de tickets durante la recuperación.
- En la primera sincronización que alcance el umbral de recuperación, una fila histórica `recovered` con ticket abierto puede cerrarse si se verifica su relación exacta con la impresora. Esto incluye tickets que un técnico dejó abiertos o reabrió antes de actualizar: el estado histórico local no registra esa intención.
- Para una fila histórica **sin vínculo guardado al activo GLPI original**, la aplicación solo adopta/cierra el ticket si GLPI ya confirma una relación `Item_Ticket` exacta con la impresora actual; el indicador booleano heredado no basta y no se crea un vínculo retroactivo. Si no se puede probar la relación, el caso permanece pendiente para revisión manual. Cuando la fila sí conserva el ID del activo GLPI original y coincide con la impresora asignada, la aplicación puede crear la relación faltante, verificarla y continuar con el cierre. Una ausencia confirmada del vínculo en un caso no verificable no se contabiliza como fallo técnico recurrente; los errores reales de consulta sí.
- El estado 6 de GLPI se confirma mediante una lectura posterior. Los tickets en estado 5 se muestran como **resueltos**, no como cerrados. Si el cierre queda pendiente, la aplicación lo reintenta en la siguiente sincronización y lo muestra como advertencia.
- Después de confirmar el cierre, las sincronizaciones saludables no vuelven a enviar el cierre. Si un técnico reabre manualmente el ticket, SMNP Printer respeta esa reapertura.
- Si una impresora local cambia a otro activo GLPI, la referencia al ticket del activo anterior se descarta; nunca se cierra ni se asocia a la nueva impresora un ticket de otro activo.

**Alertas de impresoras sin respuesta SNMP**

- Umbral predeterminado: 3 fallos consecutivos; configurable entre 1 y 20.
- La impresora se identifica mediante el ID `Printer` guardado en una sincronización GLPI anterior y exitosa. Antes de crear el ticket, se verifica que el activo siga existiendo y después se relaciona mediante `Item_Ticket`.
- Si no existe una asociación verificable, no se crea un ticket sin impresora vinculada.
- Cuando SNMP vuelve a responder, se reinicia el contador de fallos. La aplicación no cierra automáticamente el ticket ya creado.

La falta de respuesta SNMP no demuestra por sí sola que el equipo esté apagado: también puede deberse a una comunidad o usuario incorrecto, timeout, pérdida de red o filtrado del puerto UDP 161. El ticket describe el fallo de comunicación observado; el operador debe revisar el perfil y la red.

## Límites de alcance

- No instala ni requiere plugins adicionales en GLPI.
- No modifica el núcleo de GLPI ni escribe directamente en su base de datos.
- No crea activos `Printer` en GLPI; sincroniza activos previamente registrados y verificados.
- No modifica la identidad, configuración ni estado de la impresora en GLPI.
- No crea ni instala cartuchos físicos y no cambia inventario o stock.
- No ejecuta comandos SNMP SET ni cambios de configuración en la impresora.
- No garantiza que todos los fabricantes/modelos publiquen los mismos OID, métricas o niveles de consumibles.

## Requisitos

### Servidor de aplicación

- Windows Server con IIS y PHP mediante FastCGI (modelo de despliegue documentado para el proyecto).
- PHP con las extensiones `pdo_sqlite`, `sqlite3`, `mbstring`, `curl` y `snmp` habilitadas tanto en IIS como en PHP CLI si se usa la tarea programada.
- Soporte Argon2id disponible en `password_hash()` para crear la cuenta administradora.
- OpenSSL o Sodium para cifrado autenticado de secretos.
- Net-SNMP compatible con las opciones SNMPv3 que se quieran utilizar.
- No requiere Composer ni dependencias JavaScript externas.

La validación de cada entrega registra el runtime PHP realmente disponible en [VALIDATION.md](VALIDATION.md). Confirma también el `php.ini` que carga FastCGI; puede ser distinto al utilizado por la consola.

### Conectividad

- Desde el servidor de SMNP Printer hacia las impresoras: UDP 161 o el puerto SNMP configurado.
- Desde el servidor hacia GLPI: conectividad HTTP o HTTPS con el servidor GLPI y resolución DNS cuando corresponda.
- Certificados TLS de confianza para conexiones HTTPS. HTTPS mantiene la validación del certificado; no desactives la validación SSL para resolver errores de confianza. HTTP no requiere certificado y debe limitarse a redes locales confiables.
- Permiso de lectura y escritura para el Application Pool de IIS sobre el directorio `storage`.
- Para automatización, la cuenta que ejecuta la tarea programada necesita los mismos permisos sobre `storage` y acceso de red a impresoras y GLPI.

### Permisos en GLPI

El usuario técnico de la API necesita permisos para consultar y actualizar el activo `Printer`, leer y mantener `PrinterLog` y `Printer_CartridgeInfo`, y acceder a las operaciones de catálogo que se habiliten. Para crear y cerrar tickets automáticos requiere crear, leer y actualizar `Ticket`, crear relaciones `Item_Ticket` y leer el activo `Printer`. La integración vuelve a consultar el ticket inmediatamente antes del cierre para detectar cambios de estado ya guardados; no obstante, la lectura y el `PUT` no forman una operación atómica, por lo que un cambio concurrente posterior a la lectura todavía puede competir con el cierre. La creación automática de modelos requiere permisos de lectura y, cuando se habilita, de creación sobre fabricantes, modelos y compatibilidades.

Los permisos efectivos dependen de perfiles, entidades y reglas de acceso de la instalación. La prueba de conexión verifica autenticación y lectura básica; no sustituye la validación de todos los permisos de escritura de cada función.

## Instalación en IIS

1. Extrae el proyecto en una carpeta fuera del directorio público de IIS, por ejemplo `D:\WebApps\smnp-printer`.
2. Crea el sitio o aplicación IIS apuntando su **Physical Path** únicamente a `D:\WebApps\smnp-printer\public`. No publiques la raíz del proyecto: `app`, `database` y `storage` deben quedar fuera del web root.
3. Configura el Application Pool para usar PHP mediante FastCGI.
4. Habilita las extensiones PHP indicadas en **Requisitos** y reinicia el Application Pool.
5. Concede permiso **Modify** al usuario del Application Pool sobre `D:\WebApps\smnp-printer\storage`.
6. Publica el sitio por HTTPS cuando sea posible y limita su acceso a la red o usuarios administrativos autorizados. El sitio puede operar en HTTP dentro de una LAN aislada cuando no exista infraestructura de certificados.
7. Abre el sitio. En la primera ejecución se solicita crear la cuenta administradora. Después registra los perfiles SNMP y las impresoras.

La base local se crea automáticamente en `storage/printers.sqlite`. La clave de cifrado se conserva en `storage/.application-key`.

## Configuración inicial

### 1. Crear perfiles SNMP

En **Configuración → Perfiles SNMP**, crea perfiles con la versión, comunidad o usuario, puerto, timeout y reintentos adecuados. Para SNMPv3, los parámetros deben coincidir con la configuración USM del agente. Asigna el perfil correcto a cada impresora.

### 2. Registrar impresoras

Captura la IP, un nombre identificable y su ubicación. Selecciona el perfil SNMP asignado. Ejecuta el diagnóstico y revisa la identidad, contadores, consumibles, métricas de red y mensajes del agente. Si una lectura no está disponible, comprueba el firmware, la versión SNMP, la comunidad/usuario y la vista MIB permitida.

### 3. Configurar GLPI

En **Configuración → GLPI**:

1. Habilita la API REST nativa en GLPI y permite la autenticación mediante token externo.
2. Configura la URL REST V1 usando HTTP o HTTPS, por ejemplo `http://glpi-servidor/glpi/api.php/v1` en una red local sin TLS o `http://glpi-servidor/glpi/api.php/v1` en una red local sin TLS o `https://glpi.ejemplo.com/api.php/v1` cuando haya HTTPS. En instalaciones con la ruta heredada también puede usarse `/apirest.php`. HTTP no cifra los tokens; úsalo únicamente en una red confiable.
3. Captura el User Token del usuario técnico. Configura App-Token solo cuando el servidor GLPI lo requiera.
4. Ejecuta **Probar conexión GLPI**. El resultado debe indicar que la autenticación y la lectura básica fueron correctas.
5. Confirma que los activos de impresora ya existen en GLPI y que tienen serie; si se utilizará el mecanismo alternativo, prepara el campo `UUID` con la MAC validada del equipo.
6. Sincroniza primero una impresora de prueba y revisa el resultado detallado antes de habilitar sincronizaciones masivas o programadas.

### 4. Activar tareas automáticas

La sincronización programada se habilita desde **Configuración → Sincronización automática con GLPI** y ofrece intervalos configurables (el predeterminado es 60 minutos). En Windows instala la tarea desde PowerShell como administrador:

```powershell
.\scripts\install-glpi-auto-sync-task.ps1
```

Si `php.exe` no está en el PATH del sistema:

```powershell
.\scripts\install-glpi-auto-sync-task.ps1 -PhpPath "D:\PHP\php.exe"
```

La tarea `SMNP Printer - GLPI Auto Sync` se ejecuta cada minuto y el worker consulta SQLite para decidir si ya venció el intervalo configurado. Para retirar la tarea:

```powershell
.\scripts\uninstall-glpi-auto-sync-task.ps1
```

## Actualización y conservación de datos

Antes de sustituir archivos:

1. Realiza una copia de seguridad de todo el directorio `storage`.
2. Despliega los directorios `app`, `database` y `public`, además de los archivos de documentación y configuración que correspondan a la entrega.
3. **No reemplaces `storage`**. Conserva `storage/printers.sqlite` y `storage/.application-key`; también conserva los archivos SQLite auxiliares si hay operaciones activas. No borres ni regeneres la clave para resolver errores de credenciales.
4. Verifica los permisos de escritura y recicla el Application Pool.
5. Al iniciar la aplicación, las migraciones pendientes se aplican automáticamente. Consulta **Configuración → Información de la aplicación** para revisar el esquema y el historial de migraciones.

Las migraciones locales no eliminan los activos, históricos, consumibles ni catálogos almacenados en GLPI. Para retirar versiones antiguas de esta aplicación, conserva primero el respaldo de `storage`.

## Datos y seguridad

- Las contraseñas de las cuentas se almacenan mediante Argon2id.
- Comunidades SNMP, frases SNMPv3, User Token y App-Token se cifran antes de guardarse en SQLite usando Sodium o AES-256-GCM de OpenSSL.
- `storage/.application-key` es necesaria para descifrar las credenciales. Resguárdala cifrada, limita sus ACL NTFS y mantenla junto con el respaldo de la base SQLite.
- Protección CSRF, cookies de sesión `HttpOnly`/`SameSite`, expiración por inactividad y bloqueo temporal tras intentos fallidos.
- Los diagnósticos y reportes no deben mostrar credenciales ni frases secretas.
- Las consultas de impresora son de solo lectura. La sincronización GLPI realiza únicamente las escrituras descritas en esta documentación sobre recursos nativos autorizados.
- Prefiere HTTPS y limita el acceso por red/perfil de IIS. En entornos locales sin certificados puede utilizarse HTTP, considerando que las sesiones del navegador y los datos no estarán cifrados en tránsito.

## Base de datos y archivos importantes

| Ruta | Contenido |
|---|---|
| `public/` | Punto de entrada web, recursos de interfaz y configuración IIS. Es el único directorio que debe publicarse. |
| `app/` | Lógica de aplicación, seguridad, integración SNMP y comunicación con GLPI. |
| `database/migrations/` | Migraciones SQLite versionadas. |
| `bin/glpi-auto-sync.php` | Worker CLI para sincronización programada. |
| `scripts/` | Instalación y retirada de la tarea programada de Windows. |
| `storage/printers.sqlite` | Inventario local, ajustes, perfiles, diagnósticos, historial y estados de automatización. |
| `storage/.application-key` | Clave local de cifrado de credenciales. Debe respaldarse y protegerse. |
| `tests/` | Pruebas de regresión y validaciones automatizadas. |

El esquema SQLite se administra mediante migraciones. Las migraciones aplicadas se registran y verifican por checksum; no edites migraciones que ya se hayan ejecutado en una instalación.

## Diagnóstico y soporte

- Para fallos SNMP, copia el diagnóstico de la impresora desde la aplicación. Incluye OID, datos publicados y errores de lectura, pero no las comunidades ni claves.
- Para errores GLPI, consulta el diagnóstico de conexión y el historial de sincronización, incluido el detalle por campo/operación.
- Para sincronización programada, revisa **Historial de ejecuciones automáticas**, el registro de tareas de Windows y el log de PHP/IIS.
- Revisa [VALIDATION.md](VALIDATION.md) para conocer qué pruebas se ejecutaron en la entrega y qué escenarios quedaron fuera del entorno de validación.
- Consulta [DEVELOPMENT_RULES.md](DEVELOPMENT_RULES.md) para las reglas obligatorias al modificar el proyecto.
