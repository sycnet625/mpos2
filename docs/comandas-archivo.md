# Archivo automático de comandas

`palweb-comandas-archivo.timer` ejecuta cada hora `migrations/archivar_comandas.php`. Archiva y elimina las filas de `comandas` cuya `fecha_creacion` sea anterior a la hora de MySQL menos 7 días, independientemente de su estado. Una comanda puede permanecer hasta la siguiente ejecución horaria tras cumplir los 7 días. El temporizador recupera una ejecución pendiente al volver a arrancar el servidor.

Los archivos se guardan fuera de la web en `/var/log/palweb/comandas/`, directorio de root con permisos `0700`. Cada lote de hasta 500 comandas produce un TXT UTF-8 independiente con permisos `0600`. Su nombre incluye fecha, motivo y un identificador aleatorio. Cada línea es JSON: una cabecera con fecha, motivo y cantidad, seguida de los registros completos bajo `datos`. Se conservan los campos originales, incluidos `items_json` y los valores nulos. Los TXT se conservan sin caducidad automática.

Antes de borrar un lote, el proceso bloquea sus filas en una transacción, escribe el TXT temporal, sincroniza su contenido a disco, lo renombra y sincroniza el directorio. Solo entonces elimina esos mismos IDs y confirma la transacción. Un fallo al archivar cancela el borrado. Un bloqueo de archivo evita ejecuciones simultáneas. Si MySQL falla después de guardar el TXT, se conserva el archivo; un reintento puede generar otra copia de esos IDs, sin perder sus datos.

Las comandas antiguas que no tienen `fecha_creacion` se conservan en la rotación habitual porque no se puede determinar su edad. El modo de vaciado explícito también las archiva y elimina. Los registros de ventas y las notificaciones no se modifican.

## Instalación y uso

Ejecutar como root desde `/var/www`:

```bash
bash migrations/instalar_archivo_comandas.sh
php migrations/archivar_comandas.php --simular
systemctl start palweb-comandas-archivo.service
systemctl list-timers palweb-comandas-archivo.timer --no-pager
journalctl -u palweb-comandas-archivo.service
```

El script solo acepta ejecución CLI. No requiere cambios de `pos.cfg` ni credenciales nuevas. Utiliza la conexión de `db.php`, con su zona horaria. El servicio restringe las escrituras al directorio de archivo y su espacio temporal privado.

Para un vaciado completo solicitado expresamente, `php migrations/archivar_comandas.php --vaciar` archiva todas las comandas y deja la tabla vacía. No reinicia el contador de IDs ni altera su estructura. `--vaciar --simular` solo muestra la cantidad afectada.

## Verificación

`php tests/comandas_archivo_test.php` crea una tabla temporal de MySQL y comprueba retención, lotes, contenido y permisos de los TXT, repetición, exclusión simultánea, fallo de codificación sin eliminación y vaciado completo. No cambia comandas reales.
