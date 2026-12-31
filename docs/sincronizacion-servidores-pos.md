# Sincronización entre la sucursal LAN y el servidor central

Cada sucursal vende con su base de datos local. El servidor central guarda
una copia consultable de los tickets, detalles, pagos y movimientos enviados.
El saldo informado por cada almacén se mantiene separado del inventario
operativo del central. La pestaña **Dashboard → Sincronización** muestra
ambos lados, según el rol configurado en cada servidor.

## Activación en una instalación

1. Actualizar primero el servidor central y después las sucursales. Si ya
   estaba configurada una versión anterior, ejecutar
   `php pos_sync_job.php --instalar` desde la carpeta de PalWeb en cada servidor para añadir
   las tablas de configuración y de confirmaciones pendientes. La
   actualización conserva la cola, las credenciales previas y el cursor.
2. En el servidor de internet, abrir **Dashboard → Sincronización** y
   guardar el rol **Servidor central** con su URL pública, por ejemplo
   `https://central.example/pos_sync_api.php`. Autorizar cada sucursal
   con los IDs de sus almacenes. Copiar la clave que se muestra al
   autorizarla y entregarla al administrador de esa sucursal.
3. En el mismo panel del servidor local, guardar el rol **Servidor LAN**.
   Pegar la URL pública del central y la clave correspondiente a esa
   sucursal. Pulsar **Probar conexión al central**. La URL debe usar un
   certificado HTTPS de confianza. Para los traslados, registrar también
   los almacenes de destino autorizados, con un destino por línea
   (`3: 9, 10` indica sucursal 3, almacenes 9 y 10).
4. Activar la tarea en cada servidor LAN. En Windows se usa el
   [Programador de tareas](#servidor-lan-en-windows). En Linux con systemd,
   instalar o actualizar
   `migrations/palweb-sync-v2.service` y `migrations/palweb-sync-v2.timer`
   en `/etc/systemd/system/`. Ejecutar `sudo systemctl daemon-reload` y
   `sudo systemctl enable --now palweb-sync-v2.timer`. Si ya estaba
   activo, reiniciar el temporizador para aplicar el nuevo intervalo.
   Para un ciclo manual usar
   `sudo -u www-data php /var/www/pos_sync_job.php`. El central recibe
   las solicitudes y responde por HTTPS; solo las LAN ejecutan la tarea.

## Servidor LAN en Windows

En PowerShell como administrador, desde la carpeta de PalWeb. Cambia
`C:\php\php.exe` por el ejecutable PHP real de esa instalación.

```powershell
& 'C:\php\php.exe' .\pos_sync_job.php --instalar
.\migrations\instalar_sync_windows.ps1 -PhpExe 'C:\php\php.exe'
```

El instalador toma la carpeta donde está copiado PalWeb. Si hace falta
usar un `php.ini` específico, añade `-PhpIni 'C:\php\php.ini'` y usa ese
mismo archivo con `php -c` al preparar las tablas. La tarea usa la base
configurada en PalWeb, donde el Dashboard guarda las credenciales de
sincronización.

La tarea **PalWeb-Sync-LAN** se ejecuta como la cuenta integrada
**Servicio local**, incluso después de cerrar sesión. Esa cuenta necesita
permiso de lectura y ejecución en las carpetas de PalWeb y de PHP y
acceso al archivo de CA si el PHP usa uno específico. Usa rutas en un
disco local. La tarea comprueba cada minuto si toca ejecutar un ciclo y
se puede consultar o iniciar desde PowerShell:

```powershell
Get-ScheduledTaskInfo -TaskName 'PalWeb-Sync-LAN'
Start-ScheduledTask -TaskName 'PalWeb-Sync-LAN'
```

Para confirmar la instalación, pulsa **Sincronizar ahora** en el
Dashboard LAN y revisa **Último intento** tras la siguiente comprobación.
La cuenta de Windows, la repetición y la política de instancias siguen
las opciones del Programador de tareas de Microsoft.
[Cuenta de servicio](https://learn.microsoft.com/powershell/module/scheduledtasks/new-scheduledtaskprincipal)
[Repetición](https://learn.microsoft.com/windows/win32/taskschd/taskschedulerschema-duration-repetitiontype-element)

## Configuración compartida

El panel usa el ID de empresa y sucursal de la instalación local.
Mantener una sola base operativa por sucursal. Si se reemplaza su
servidor, conservar la cola, el cursor y la numeración del Kardex.
Cambiar la URL debe apuntar a la misma copia central o a su restauración,
para conservar las posiciones de descarga. Un central vacío necesita
un procedimiento de restauración antes de continuar.

Se puede seguir leyendo una configuración previa en
`/etc/palweb/sync-v2.json`. Al guardar en el Dashboard, la configuración
de BD tiene prioridad. El central guarda la huella de cada clave y la
muestra en texto solo al generarla o reemplazarla. La LAN guarda su
clave para poder autenticarse. Proteger las copias de su base de datos.
Antes de dejar de usar el sincronizador antiguo, respaldar ambas bases
y reconciliar sus pendientes. Sus eventos no se migran automáticamente.

## Enlaces lentos o intermitentes

- Cada petición combina cambios de salida, confirmaciones y publicaciones
  de entrada. Solo viajan eventos pendientes y publicaciones posteriores
  a la posición local. Se comprimen ambos sentidos con gzip cuando baja
  el tamaño. Con la extensión PHP cURL se reutiliza la conexión HTTPS
  durante el ciclo. Si falta, se mantiene el intercambio comprimido
  mediante el transporte HTTPS de PHP.
- Si un lote se corta, el servidor LAN guarda los identificadores en
  tránsito, incluso si la tarea se reinicia. Al reconectar consulta esos
  identificadores y reenvía únicamente los eventos que el central no
  confirmó. Cada publicación de entrada avanza la posición en la misma
  transacción que aplica el cambio.
- Los lotes se reducen tras un corte y crecen al recuperarse el enlace.
  Una venta individual se conserva entera. Se permiten dos reintentos
  inmediatos con pausa creciente. La tarea programada comprueba cada minuto:
  en curso normal sincroniza aproximadamente cada hora; ante error o si
  quedan lotes por procesar, reintenta a los cinco minutos. Una solicitud
  manual evita ambas esperas y tiene prioridad en la siguiente comprobación.
  El cliente admite hasta 900 KiB de JSON por evento individual.

## Operación

- **Revisar pendientes.** En la LAN cuenta todos los eventos en cola y
  consulta al central cuántas publicaciones faltan a partir de la última
  posición aplicada. Comprueba los primeros 50 pendientes y las últimas
  20 confirmaciones locales contra los recibos del central. Si no hay
  internet, muestra el resultado local y deja la descarga sin verificar.
  En el central, la revisión por sucursal muestra el último estado
  informado por cada LAN, con la hora del contacto.
- **Sincronizar ahora.** En el Dashboard LAN guarda una solicitud
  persistente. La tarea programada la recoge en aproximadamente un minuto si
  está instalado y activo. Si una revisión reciente detectó recibos
  ausentes en el central, se puede marcar su reenvío. Se conservan sus
  identificadores. La revisión no compara tablas completas ni modifica
  datos comerciales.
- **LAN.** La pestaña informa cuántos eventos y tickets esperan envío,
  el más antiguo, último intento, confirmación, posición de descarga y
  último error. Al perder internet el POS sigue usando MySQL local. La
  siguiente ejecución reintenta desde la cola persistente. Los eventos
  confirmados se conservan para auditoría.
- **Central.** La pestaña muestra la actividad de cada sucursal, los
  últimos tickets y los últimos saldos informados. Un administrador
  puede descargar un ticket con su cabecera, detalles, pagos y movimientos
  capturados en el cobro. La copia central se guarda en tablas propias
  `pos_sync_*`; los reportes contables existentes siguen usando las
  tablas operativas del sitio donde se ejecutan.
- **Catálogo y precios.** Guardar primero el cambio en el central y
  publicarlo por SKU desde el Dashboard. La ficha simple y precios base
  se publican a todos. El precio específico se publica a la sucursal
  seleccionada. Si ese SKU no tiene precio específico en el central,
  publicar ese precio elimina la excepción local y vuelve al precio base.
  Combos, recetas, imágenes y eliminaciones de productos no se
  distribuyen por este flujo. Publicar la ficha antes que el precio
  específico al dar de alta un SKU nuevo.
- **Traslados.** Se despachan por SKU desde el Dashboard de la sucursal.
  Se descuentan del origen inmediatamente. El destino recibe el aviso
  en su próxima descarga y solo aumenta su stock al pulsar **Confirmar
  recepción** después de la llegada física. La confirmación vuelve al
  origen a través del servidor central.

La copia de tickets empieza con eventos nuevos generados después de
activar la configuración. Las categorías opcionales tienen su propio
alcance, descrito abajo. Este intercambio no sustituye una copia integral
de la base. Los saldos aparecen al
recibirse un movimiento de cada almacén y SKU. Conservar respaldos
independientes y probar su restauración. El saldo de otra sucursal puede
tener retraso y no se usa para autorizar ventas locales.

## Datos incluidos y excluidos

| Sentido | Fuente | Contenido |
| --- | --- | --- |
| LAN → central | `ventas_cabecera`, `ventas_detalle`, `ventas_pagos` | Tickets que registra el POS y tickets de devolución o anulación. Incluye cabecera, líneas y filas de pago que existan. La cabecera puede incluir nombre, teléfono, dirección o referencia de pago cuando el ticket los contiene. |
| LAN → central | `kardex` | Movimientos realizados mediante el motor de Kardex. Incluye SKU, almacén, fecha, tipo, cantidad, saldos anterior y resultante, referencia, costo y usuario. El central calcula su vista de saldos con estos eventos. |
| Central → LAN | `productos`, `productos_precios_sucursal` | Solo fichas simples y precios publicados desde el Dashboard. La ficha lleva SKU, nombre, categoría, unidad, códigos de barras, costo, precios base y las banderas de uso del POS. El precio específico llega a la sucursal destinataria. |
| LAN ↔ central ↔ LAN | `pos_sync_traslados` | Despachos, recepciones y confirmaciones tramitados en el Dashboard. El aviso solamente llega a las sucursales implicadas. |
| LAN → máster, opcional | `productos`, `productos_precios_sucursal` | Productos simples, nombre, categoría, unidad, códigos de barra, atributos POS y precios. Los precios específicos quedan limitados a la sucursal de origen. |
| LAN → máster, opcional | Fotos locales de producto | Foto principal y fotos secundarias. El máster recibe bloques verificables y permite revisar la foto antes de publicarla. |
| LAN → máster, opcional | `caja_sesiones` | Solo turnos cerrados. Incluye fecha, cajero, almacén, apertura, importes de cierre, diferencia y nota. Se guarda por sucursal e ID local en `pos_sync_aportes`. |
| LAN → máster, opcional | Resumen de `ventas_cabecera` y `ventas_pagos` | Totales diarios por almacén, cantidad de tickets, devoluciones, venta bruta, venta neta e importes agrupados por método de pago. No incluye fichas de clientes. |

El flujo excluye las demás tablas operativas. Por ejemplo, no copia
`stock_almacen` directamente, sesiones de caja abiertas, `pos_cashiers`, `users`,
`clientes`, `clientes_tienda`, `comandas`, `categorias`, las tablas de
reservas ni los registros de `transferencias_cabecera` y
`transferencias_detalle` del flujo antiguo. Tampoco replica proveedores,
compras completas, inventarios históricos, usuarios, PIN, otros archivos
o configuraciones. Los movimientos de una compra pueden
viajar si pasaron por Kardex, aunque la ficha completa de la compra quede
local. No se distribuyen tickets de una sucursal a las otras sucursales.

### Subidas opcionales desde el Dashboard

Actualiza el máster antes de las LAN y ejecuta `php pos_sync_job.php --instalar`
en ambos lados para preparar las tablas de aportes. En cada LAN, abre
**Dashboard → Sincronización → Qué enviar desde esta LAN al servidor máster**.
Las cinco categorías empiezan desactivadas. Guardar las opciones solicita
un ciclo. El primer escaneo incluye las fichas y cierres existentes,
y las estadísticas de hoy y de los 30 días anteriores. Los escaneos
siguientes envían solo versiones nuevas. Desactivar una categoría pausa
sus pendientes conservando la cola y las copias ya recibidas.

Un SKU libre se incorpora al catálogo del máster. Un cambio sobre un SKU
existente queda en revisión si su ficha es distinta. Un precio de sucursal
se aplica si el precio del máster sigue en la misma versión conocida por
la LAN. El encargado puede comparar datos y resolver los conflictos desde
**Aportes de las sucursales al máster**. Para distribuir el catálogo
aprobado a otras sucursales se usa la publicación existente en el máster.
Las recetas, los combos, el borrado de fichas y fotos y las tablas
contables completas quedan fuera de estas opciones.

Cada foto admite hasta 5 MiB. Se divide en bloques de 48 KiB, se verifica
la huella al reunirlos y se reutiliza el contenido cuando dos ranuras
tienen la misma foto. Las fotos aprobadas se publican bajo
`assets/product_images/sync-aprobadas/`; el usuario de PHP del máster
necesita acceso de escritura a la carpeta de imágenes.
