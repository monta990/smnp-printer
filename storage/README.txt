Este directorio contiene la base SQLite, la clave local de cifrado y datos de diagnóstico.
No debe publicarse dentro del sitio IIS. Otorga permisos Modify únicamente al Application Pool dedicado y administradores autorizados.
Incluye printers.sqlite, sus archivos WAL/SHM y .application-key en una copia de seguridad cifrada.
Nunca distribuyas el archivo .application-key junto con el código fuente o el ZIP de instalación.
