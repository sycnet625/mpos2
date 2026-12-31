# Reservas PalWeb para Android

Introduzca la URL HTTPS de la instalación y una cuenta de administrador. Junto a `reservas.php` y `login.php` deben estar `reservas_movil_sesion.php`, `reservas_movil_nuevas.php` y `reservas_movil_acciones.php`.

El calendario se actualiza al abrirlo y aproximadamente cada minuto mientras está visible. La agenda muestra las reservas desde hoy hasta el final del mes siguiente. El acceso sin conexión muestra los meses guardados y los detalles que se hayan consultado antes; los cambios se guardan en una cola local y se envían cuando vuelve la conexión. Al cerrar sesión se borra la caché. Ajustes permite seleccionar antelación de 1 a 30 días, hora y tipos de avisos; también configurar el PIN propio de 4 dígitos al abrir la aplicación. El PIN `0000` desactiva el bloqueo.

Las acciones de estado y los abonos comprueban sesión de administrador, token CSRF, empresa y sucursal. Los abonos administrativos desde la app están disponibles para las reservas, sin abrir movimientos de caja. Las entregas de otras reservas procesan inventario mediante Kardex en una transacción y no repiten el descuento al reintentar. La app ofrece únicamente los cambios válidos para el estado actual. Web Cakes permite marcar Entregada desde cualquier estado activo, además del flujo Confirmada → En preparación → Lista → En camino; permite cancelar antes de la entrega. Las reglas se validan también en el servidor.

Un servicio con notificación visible busca novedades aproximadamente cada minuto mientras Android permita su ejecución, con una tarea periódica de respaldo. La primera sincronización establece el punto de partida sin anunciar reservas antiguas. Los avisos requieren conexión, sesión válida y permiso de notificaciones. Android puede retrasar o detener el servicio; no se garantiza vigilancia continua ni una hora exacta. Los eventos de la plataforma se reciben mediante consultas del servicio y se muestran como notificaciones nativas de Android; no se utiliza Firebase ni Web Push en la APK. Configure la zona horaria del negocio en el teléfono.

Para compilar: Android SDK 36, build-tools 35.0.0, JDK 17 y Gradle 8.11.1 mediante el wrapper; ejecutar `./gradlew :app:assembleDebug`. El APK de depuración se genera en `app/build/outputs/apk/debug/`. Para distribución estable debe generarse una versión de producción firmada.

## Versión 2.3 · ubicación adaptativa e historial por fechas · código 14

Cada lote incluye primero la muestra más reciente y después hasta 99 muestras antiguas pendientes. Si la captura reciente no tiene coordenadas, también se prioriza la última posición disponible. La confirmación retira exactamente las muestras enviadas, conservando las demás aunque se agreguen nuevas. Esto permite actualizar el mapa al recuperar conexión sin esperar a descargar todo el historial atrasado. Se mantienen los límites de envío de 20 minutos, una hora de madrugada/batería baja y dos horas con batería muy baja.

Tres posiciones recientes, con precisión de hasta 100 metros y al menos diez minutos sin desplazamiento significativo, permiten pasar de 5 a 15 minutos entre capturas. Se compara contra una posición de referencia para detectar también desplazamientos graduales. Las posiciones antiguas, repetidas o imprecisas no confirman reposo. Al detectar desplazamiento se vuelve a cinco minutos. El sensor de movimiento significativo, cuando existe y el servicio está activo, permite salir del reposo sin esperar la siguiente captura. En equipos sin ese sensor, el cambio se comprueba en la siguiente captura. Los límites de batería de 20 % y 10 % prevalecen sobre el movimiento.

`TelemetryLocation` usa Fused Location Provider con prioridad equilibrada y tiempo de espera limitado; integra las fuentes disponibles del teléfono. Si Google Play Services no está disponible o no devuelve ubicación, conserva el proveedor nativo de Android con GPS/red. La dependencia `play-services-location:21.3.0` se fija por compatibilidad con AGP 8.10.1; el proyecto activa AndroidX. No requiere una clave de Google Maps. Referencias: [solicitudes de ubicación](https://developers.google.com/android/reference/com/google/android/gms/location/CurrentLocationRequest.Builder), [sensor de movimiento](https://developer.android.com/develop/sensors-and-location/sensors/sensors_motion#sensors-motion-significant).

`LocationService` declara únicamente el tipo foreground `location`, tiene una notificación propia y se inicia con la actividad visible y el permiso de ubicación concedido. `SyncService` conserva únicamente `dataSync`: su límite de ejecución no detiene el servicio de ubicación. El registro se detiene al desactivar la opción, perder el permiso o salir de la cuenta. JobScheduler mantiene un respaldo sin requisito de conexión y calcula la próxima captura o envío según batería y reposo. Se conservan las restricciones normales de Android; no se garantiza ejecución exacta ni se reinicia un servicio foreground de ubicación desde el arranque del teléfono. [Tipos de servicio de Android](https://developer.android.com/develop/background-work/services/fgs/service-types#location).

El servidor amplía la retención a 30 días desde la captura, con un máximo de 10 000 muestras por terminal/empresa/sucursal. La limpieza física se aplica al recibir muestras de ese terminal; la vista excluye las posiciones caducadas aunque el terminal no vuelva a conectarse. `rmt.php` permite filtrar por fechas, muestra siete días por defecto y carga hasta las 3000 muestras más recientes del intervalo. Si alcanza ese límite, indica que se reduzcan las fechas. El mapa usa renderizado Canvas para recorridos grandes. Los registros que se eliminaron con el límite anterior de 100 muestras no se pueden recuperar.

Publicar `reservas_movil_telemetria.php`, `rmt.php`, `rmt_vista.php` y `assets/js/reservas-terminales-mapa.js`, además de la APK y su aviso de versión. El esquema e índice existentes sirven; no requiere migración SQL ni cron nuevo. `migrations/limitar_historial_terminales.php` se adapta a los nuevos límites y conserva su respaldo privado previo si se ejecuta manualmente para limpiar datos anteriores.

Las comprobaciones de la versión 2.2 también cubren prioridad y confirmación del búfer, reposo/movimiento, prevalencia de batería y conservación por fecha/cantidad. La prueba de interfaz `node tests/rmt_ui_test.cjs` comprueba filtros y mapa móvil con datos ficticios. Validación en teléfono pendiente: equipos con/sin Google Play Services; reposo y salida de reposo con/sin sensor; pantalla apagada; permisos retirados; caída del servicio de sincronización; batería baja y recuperación de conexión con un búfer grande.

## Versión 2.2 · búfer de ubicaciones y ahorro de batería · código 13

La ubicación del terminal se captura cada 5 minutos y se envía en lotes cada 20 minutos. De 1:00 a 6:00, según la hora local del teléfono, las capturas siguen cada 5 minutos y los envíos pasan a una hora. Con batería al 20 % o menos, captura y envío pasan a una hora; al 10 % o menos, a dos horas, incluso de madrugada. Los umbrales también se aplican mientras se carga el teléfono. Las consultas de reservas y notificaciones mantienen su frecuencia independiente.

El búfer privado del teléfono persiste al cerrar/reabrir, reiniciar o perder conexión y se separa por servidor, usuario, empresa y sucursal. Conserva como máximo 2016 muestras (una semana a cinco minutos); al llenarse descarta las más antiguas. Cada intento envía hasta 100 muestras y solo las retira tras confirmar la recepción completa. Una respuesta perdida permite reintentar sin duplicar puntos en el servidor. El primer envío se intenta inmediatamente; los siguientes intentos respetan el intervalo, incluidos los fallidos. Sin conexión se sigue capturando. La ubicación conserva su fecha GPS y precisión; no se inventan posiciones si faltan permisos o señal.

El servicio con notificación recoge las muestras independientemente de las consultas de reservas; una tarea de respaldo sin requisito de red conserva el registro cuando Android permite ejecutarla. Se mantienen los permisos y el interruptor existentes. Android puede retrasar las tareas o detener el servicio: estos intervalos son objetivos, no alarmas exactas. No se solicitan alarmas exactas ni exenciones de ahorro de batería. Después de un reinicio, el sistema puede aplazar el trabajo en segundo plano; abrir la app reanuda el servicio.

Desplegar `reservas_movil_log.php`, `reservas_movil_telemetria.php` y `rmt_vista.php` antes de publicar la APK. El endpoint valida el lote completo y su contexto administrativo/CSRF antes de guardarlo en una transacción. El campo existente `hora` conserva ahora la fecha y segundo de captura de cada muestra nueva; el índice existente deduplica reintentos. Las APK anteriores siguen enviando el formato horario. No se necesita migración, tokens ni cron. El mapa conserva las últimas 100 muestras por terminal; deja de significar 100 horas cuando recibe muestras cada cinco minutos.

Comprobaciones desde la raíz del sitio:

```bash
php tests/reservas_movil_telemetria_test.php --db
python3 tests/run_reservas_telemetry_host.py --json /ruta/json.jar
cd apk/ReservasMovil
./gradlew :app:assembleDebug :app:assembleDebugAndroidTest :app:lintDebug
```

`TelemetryTests` también se incluye en el ejecutor Android `AccessInstrumentation`. Validación en teléfono: actualizar conservando firma y ajustes; comprobar cuatro muestras separadas por cinco minutos en un envío normal; desactivar red, cerrar/reabrir y reconectar; verificar que no se duplican puntos; simular 20 %, 10 %, recuperación de batería y los límites 1:00/6:00; comprobar con pantalla apagada, reinicio, permiso denegado y registro desactivado. La validación de recepción GPS y del ahorro real requiere un teléfono o emulador.

## Versión 2.1 · notificaciones de plataforma · código 12

La APK se registra automáticamente como suscriptor nativo en `reservas_movil_suscripciones`, separado de las suscripciones Web Push del navegador. Ajustes → Recibir eventos de PalWeb → Elegir eventos permite seleccionar ventas, aperturas/cierres de caja, reservas, cakes/dulces, comandas y eventos del bot. La selección y la activación se guardan por instalación, servidor y cuenta/empresa/sucursal; se sincronizan en la siguiente consulta con conexión. Los eventos nuevos del servidor también aparecen al actualizar la lista. Los interruptores generales del servidor siguen determinando qué eventos se generan.

Desplegar `push_schema.php`, `push_notify.php`, `reservas_movil_notificaciones.php` y `reservas_movil_api.php`. Ejecutar `php migrations/add_reservas_movil_notificaciones.php`: añade empresa/sucursal a los avisos nuevos e instala la tabla de suscripciones. El historial anterior queda intacto y sin ámbito; no se atribuye a ninguna sucursal ni se anuncia a la APK. El transporte usa sesión administrativa, CSRF y el contexto comprobado del servidor; no requiere claves adicionales ni cron.

El servicio consulta los avisos aproximadamente cada minuto mientras Android le permite funcionar. La tarea JobScheduler de respaldo es periódica, con un intervalo mínimo de 15 minutos y retrasos adicionales según Android. No es entrega push instantánea por Firebase. Android limita el servicio `dataSync` en segundo plano; consultar sus [límites oficiales](https://developer.android.com/develop/background-work/services/fgs/timeout). Cada terminal mantiene su cursor y los avisos no modifican `push_notifications.leida`. Al inscribirse o sincronizar un cambio de filtros se establece un punto de partida nuevo sin descargar el historial. Los reintentos usan identificadores de notificación estables para no duplicar tarjetas. Un lote entrega hasta 50 avisos; los siguientes se recogen en las siguientes consultas. Los avisos requieren conexión, sesión válida y permiso de notificaciones; si se bloquean en Android se pausa la recepción. Al pulsar un aviso se abre la APK con su bloqueo habitual. Salir desactiva la suscripción si hay conexión, detiene las consultas y retira las notificaciones locales.

Comprobaciones: `php tests/reservas_movil_notificaciones_test.php --db` usa exclusivamente tablas temporales. Compilar con `./gradlew :app:assembleDebug :app:assembleDebugAndroidTest :app:lintDebug`. El ejecutor `AccessInstrumentation` incluye preferencias y separación por sucursal; ejecutarlo en teléfono/emulador con el comando de instrumentación descrito más abajo. Validación manual: actualizar desde la versión anterior, permitir notificaciones, elegir caja y generar una apertura/cierre; comprobar el aviso de Android y que una venta desmarcada no aparece, probar otro teléfono, apagar/encender red y verificar que no se repiten las tarjetas, desactivar la suscripción y cerrar sesión.

## Versión 2.0 · API 36 · código 11

Antes de actualizar la APK hay que desplegar los PHP del servidor y ejecutar `php migrations/add_reservas_movil_2.php`. La migración crea cuatro tablas sin modificar pedidos existentes. La API anterior de lectura mensual se conserva. La nueva sincronización envía revisiones de cada mes y recibe filas cambiadas y referencias retiradas. SQLite conserva cambios pendientes aunque una reserva cambie de mes.

### Cakes y propuestas visuales

En Nueva, el botón Cake a medida permite reservar un diseño sin seleccionar un artículo de inventario. Usa el mismo código de servicio `CAKE-A-MEDIDA` que la web. Al personalizar un producto del catálogo se conserva su código para inventario y se aplica el precio del modelo elegido. Cada línea tiene su propio diseño. Las cantidades de cakes son enteras. Los pedidos Web Cakes anteriores conservan las restricciones de edición. El cálculo se comparte con la web mediante `cakes_precios.php`. El catálogo de la APK se actualiza al sincronizar y tiene una copia inicial para trabajar sin conexión.

La vista previa local es una ilustración. Para generar imágenes reales hay que configurar `OPENAI_API_KEY` en el entorno privado del proceso PHP-FPM, fuera del directorio web. Se admite cambiar el modelo con `RESERVAS_IMAGE_MODEL`. El servidor utiliza la [API de imágenes de OpenAI](https://developers.openai.com/api/docs/guides/image-generation), con solicitudes HTTPS salientes y respuestas JPEG. El tiempo de espera del proveedor es de 105 segundos. Revisar también el tiempo de espera de FastCGI en instalaciones que interrumpan solicitudes largas. No incluir claves en el APK, Git ni la configuración pública. La generación remota requiere conexión y puede tener costo. El límite inicial es de diez solicitudes diarias por usuario, empresa y sucursal, incluidos intentos fallidos. Solo se envía la descripción del modelo y el tema tras confirmación, sin los campos de cliente ni la dedicatoria. Evitar datos personales en el tema. Las imágenes se almacenan en la base de datos, incluso las propuestas descartadas. Los administradores de la sucursal pueden ver la referencia adjunta desde el detalle de la reserva en la APK o en la web.

### Operación y reparto

- Panel muestra reservas, importes y pagos de hoy, cantidad de mañana, pendientes y atrasadas. Sin conexión usa la copia local. Buscar consulta por número, nombre, teléfono, dirección o producto. El widget muestra hasta tres próximas reservas guardadas sin nombres ni direcciones.
- En Ajustes se activa la biometría del sistema a partir de Android 9 con PIN de respaldo. Tema permite seguir el modo del teléfono. En Opciones se imprime un comprobante o una orden de producción con una impresora térmica ESC/POS vinculada por Bluetooth clásico, perfil serie SPP.
- Calcular envío por barrio usa la misma tabla que la tienda y la tarifa por kilómetro de la instalación. Se puede volver a importe manual.
- Desde Reparto, crear un código privado por repartidor y entregarlo por un medio seguro. El código se muestra al crearlo y se almacena cifrado en el teléfono del repartidor. Este inicia sesión con Entrar como repartidor. No necesita una cuenta administrativa. Revocar el acceso libera sus pedidos y deja de aceptar el código.
- Asignar desde la reserva sincronizada o desde el listado del día. Se puede buscar la dirección mediante el geocodificador del teléfono y confirmar en el mapa, o marcar el punto directamente. Optimizar pide el origen, conserva las franjas de una hora y elige la parada más próxima dentro de cada franja. Las distancias son en línea recta. El mapa usa Leaflet y teselas de OpenStreetMap. La navegación por calles se abre en la aplicación de mapas del teléfono.
- El repartidor puede pasar de Lista a En camino y después a Entregada. Para compartir ubicación debe tener una entrega de hoy en camino, conceder el permiso y pulsar Compartir. Se intenta enviar aproximadamente cada minuto con el reparto abierto. Detener o salir interrumpe el envío. Administración ve la última posición durante un máximo de tres minutos desde la recepción y solamente con una ruta activa. El acceso de reparto usa una API separada del registro horario de terminales administrativos.
- Las actualizaciones se descargan en segundo plano por defecto. El usuario puede desactivar la descarga en Ajustes. La instalación siempre necesita confirmación del sistema.

### Comprobaciones de la versión 2.0

Desde la raíz, con JDK 17 y el archivo de prueba org.json disponible en `JSON_JAR`, ejecutar

```bash
php tests/reservas_movil_sync_test.php
php tests/reservas_movil_entrega_test.php
php tests/cakes_admin_test.php
python3 tests/run_reservas_offline_host.py --json "$JSON_JAR"
node tests/reservas_movil_mapa_test.cjs
D=apk/ReservasMovil/app/src
mkdir -p /tmp/reservas-java-test
javac -cp "$JSON_JAR" -d /tmp/reservas-java-test "$D"/main/java/net/palweb/reservas/{CakeDesign,RouteOrder}.java "$D"/test/java/net/palweb/reservas/DesignRouteTest.java
php tests/reservas_movil_cotizaciones.php | java -cp "/tmp/reservas-java-test:$JSON_JAR" net.palweb.reservas.DesignRouteTest
cd apk/ReservasMovil
./gradlew :app:assembleDebug :app:assembleDebugAndroidTest :app:lintDebug
```

## Actualizaciones OTA

La app consulta `reservas_movil_version.php` al iniciar (como máximo una vez al día) y dispone del botón «Actualizar app». La descarga procede de `res.apk` en la misma instalación HTTPS, comprueba tamaño, SHA-256, paquete y versión y abre el instalador del sistema, que exige confirmación y comprueba la firma. En Android 8 o posterior puede ser necesario habilitar la instalación desde esta aplicación.

Para publicar una nueva versión: aumentar `versionCode` y `versionName` en `app/build.gradle`, compilar y firmar con la misma clave que la versión instalada, publicar el nuevo `res.apk` y actualizar los campos de versión en `reservas_movil_version.php`. La versión actual usa una clave de depuración; conservar esa misma clave para actualizar estas instalaciones. El cambio a una clave de producción exige planificar la migración porque Android no permite actualizar una app con otra firma.

## Calendario y comprobaciones de la versión 1.4

Amarillo indica que todas las reservas del día están pendientes. Azul indica confirmadas, en preparación, en camino o una mezcla de pendientes y finalizadas. Verde agua indica listas cuando no quedan otras pendientes o en curso. Verde indica que las reservas no canceladas ya se completaron. Rojo indica que todas están canceladas. Los días vacíos conservan el fondo del tema. Cada reserva de la lista diaria también muestra su propio color. El calendario se recarga después de modificar un estado.

La lógica de estados y agrupación de colores se puede verificar sin Android:

```bash
mkdir -p /tmp/reservas-java-test
javac -d /tmp/reservas-java-test app/src/main/java/net/palweb/reservas/ReservationStatus.java app/src/test/java/net/palweb/reservas/ReservationStatusTest.java
java -cp /tmp/reservas-java-test net.palweb.reservas.ReservationStatusTest
```

El servidor dispone de `php tests/cakes_admin_test.php`, desde la raíz del sitio, con tablas temporales y sin modificar reservas reales. No requiere migración SQL. Al actualizar el servidor, desplegar juntos `cakes_admin.php` y `reservas_movil_acciones.php`. La APK 2.0 usa `versionCode 11`.

## Acceso y terminales: versión 1.5

«Salir» tiene fondo rojo y elimina la sesión, el acceso recordado y la caché. Después de iniciar sesión una vez en esta versión, la app conserva el acceso cifrado mediante Android Keystore y renueva automáticamente las sesiones caducadas. Las credenciales rechazadas por el servidor requieren un nuevo acceso. Una desconexión no borra el acceso guardado. La URL inicial para instalaciones nuevas es `https://www.palweb.net/`.

El primer acceso ofrece configurar un PIN opcional. `0000` abre directamente sin PIN; otro código exige exactamente cuatro dígitos y confirmación. Ajustes permite cambiarlo o desactivarlo con `0000`. El PIN se solicita al abrir o volver a la app después de dejarla en segundo plano. Cinco errores activan una pausa de 30 segundos. El bloqueo cubre las pantallas y diálogos, mientras los recordatorios siguen funcionando.

En Ajustes puede activarse «Enviar nombre del terminal y ubicación al servidor cada hora». Está activado por defecto desde la versión 1.6; se conserva una desactivación elegida previamente por el usuario. El primer inicio explica el envío antes de permitir registros. Android solicita permiso de ubicación; la opción de permiso en segundo plano permite elegir «Permitir siempre». La notificación del servicio indica que el registro está activo. Se envía el nombre disponible del dispositivo (o fabricante/modelo), un identificador aleatorio de esta instalación, versiones de Android/app y la ubicación disponible con fecha y precisión. No utiliza IMEI ni identificadores de hardware. Si falta permiso, posición o ubicación activada, se registra ese estado sin inventar coordenadas. Las ubicaciones antiguas se identifican como «última conocida».

El envío ocurre durante la sincronización, como máximo una vez por hora por instalación; requiere conexión y que Android permita la ejecución. La app no puede garantizar una captura GPS exacta cada hora si Android detiene el servicio. El servidor exige sesión administrativa y CSRF, obtiene empresa/sucursal de su configuración y deduplica por terminal y hora. Los registros se consultan en `rmt.php`, solo para administradores de la sucursal. La página permite seleccionar un terminal, consultar sus últimos 100 registros horarios, trazar los puntos y destacar una ubicación en un mapa interactivo. La librería Leaflet se sirve localmente y el mapa base usa teselas de OpenStreetMap. El trazado une muestras horarias, sin calcular rutas por carretera.

Desplegar `reservas_movil_acciones.php`, `reservas_movil_entrega.php`, `cakes_admin.php`, `reservas_movil_log.php`, `reservas_movil_telemetria.php` y `rmt.php` junto al resto de endpoints móviles. Preparar la tabla con `php migrations/add_reservas_movil_terminal_log.php`; el endpoint también la crea si todavía no existe. No hacen falta tokens adicionales ni tareas cron nuevas. Publicar `res.apk` y `reservas_movil_version.php` con versión 1.7 / código 8 y la misma firma instalada.

Comprobaciones de servidor desde la raíz del sitio:

```bash
php tests/cakes_admin_test.php
php tests/reservas_movil_entrega_test.php
php tests/reservas_movil_telemetria_test.php --db
```

Las pruebas usan tablas temporales y no cambian reservas, existencias ni registros reales.

Pruebas Android de acceso, PIN y almacenamiento cifrado: `gradle :app:assembleDebugAndroidTest`. El ejecutor utiliza preferencias separadas y respuestas simuladas, sin consultar el servidor. Para ejecutarlas en un dispositivo de prueba:

```bash
adb install -r app/build/outputs/apk/debug/app-debug.apk
adb install -r app/build/outputs/apk/androidTest/debug/app-debug-androidTest.apk
adb shell am instrument -w net.palweb.reservas.test/net.palweb.reservas.AccessInstrumentation
```

Validación manual en teléfono: cerrar/abrir y reiniciar con sesión guardada; probar PIN incorrecto/correcto, vuelta desde segundo plano y `0000`; activar el registro, conceder permisos y comprobar nombre, precisión y fecha en el servidor; desactivarlo y confirmar que cesan los envíos; comprobar color verde agua y entrega desde Confirmada. Las pruebas Android se han compilado; su ejecución y la recepción GPS necesitan un teléfono o emulador disponible.

## Permisos iniciales: versión 1.6

El primer inicio (también el primero después de actualizar desde una versión sin este asistente) presenta el envío horario activado y solicita los permisos necesarios. Primero se solicitan notificaciones en Android 13 o posterior y ubicación en uso; después, ubicación en segundo plano en un paso separado y autorización para instalar actualizaciones. En Android 11 o posterior, «Permitir siempre» se selecciona desde los ajustes del sistema. Android conserva la decisión del usuario y cada paso puede omitirse. Los permisos automáticos de Internet, arranque y servicio no generan un diálogo de aprobación.

El asistente se completa una vez por instalación. La telemetría no envía registros antes de terminar esa pantalla inicial. Rechazar permisos no bloquea el acceso a las reservas; la opción puede modificarse posteriormente en Ajustes. La autorización para instalar actualizaciones mantiene la confirmación de cada APK por Android. La app no puede concederse permisos por sí misma.

Validación manual adicional: instalación nueva, aprobación o rechazo de cada permiso, vuelta desde ajustes de Android, actualización conservando un envío desactivado manualmente y reapertura sin repetir el asistente.

## Historial y mapa de terminales

`rmt.php` es el acceso administrativo desde «Terminales y mapa» en `reservas.php`. El nombre anterior redirige a la nueva página conservando los parámetros. `rmt_vista.php` contiene la vista, `assets/js/reservas-terminales-mapa.js` controla el mapa y `assets/vendor/leaflet/` contiene Leaflet 1.9.4 y su licencia.

Cada envío conserva únicamente los últimos 100 registros horarios de ese terminal, empresa y sucursal, dentro de la misma transacción. Los registros sin coordenadas se muestran en la tabla y no se dibujan como posiciones. Para aplicar el límite a historiales anteriores, ejecutar `php migrations/limitar_historial_terminales.php`; guarda un respaldo privado de los registros descartados antes de borrarlos. No requiere una nueva APK.

## Trabajo sin conexión, formulario y diagnóstico: versión 1.7

La barra del calendario añade **Nueva**, **Pendientes** y **Diagnóstico**. Desde las opciones del detalle se puede **Editar reserva**. La edición admite cliente, teléfono, dirección, fecha/hora, notas, productos, cantidades, precios y mensajería de reservas habituales. Se puede introducir un abono al crear; los abonos posteriores usan su acción propia. Las reservas finalizadas no se editan. Web Cakes conserva diseño, productos y precio originales y permite editar los datos del cliente y la fecha, actualizando también el seguimiento del pedido.

Es necesario iniciar sesión y descargar una vez el catálogo y los meses que se usarán sin conexión. Después, las lecturas muestran la copia local inmediatamente. Se pueden crear reservas nuevas y editar las descargadas, cambiar estados y registrar abonos sin conexión. El catálogo guardado admite la búsqueda local por nombre o código. Los meses no descargados no contienen reservas remotas hasta que se consulten con conexión. Los datos de versiones anteriores necesitan una descarga inicial en esta versión antes de permitir su modificación sin internet.

`reservas_trabajo_local.db` guarda las reservas y la cola de operaciones en SQLite. El calendario distingue los estados locales con «Pendiente de envío», «Conflicto» o «Revisar envío». Cada operación lleva un UUID persistente; los cambios sucesivos sobre una misma reserva se encadenan. Una creación local recibe su identificador definitivo al sincronizar. Se intentan enviar al guardar, durante las revisiones del calendario y en el servicio/tarea de sincronización. Android puede retrasar la ejecución de tareas en segundo plano. El botón «Sincronizar ahora» permite intentarlo manualmente.

La cola se separa por URL, usuario, empresa y sucursal. Salir no borra cambios pendientes: se recuperan al volver con la misma cuenta. Cambiar de cuenta o sucursal no los envía a otro contexto. Desinstalar la app o borrar sus datos sí elimina la copia local y los cambios aún no enviados. No hay exportación o recuperación de esos cambios desde el servidor hasta que hayan sido aceptados.

El servidor conserva una respuesta por operación en `reservas_movil_operaciones`, dentro de la misma transacción que la reserva o el inventario. Reintentar tras perder una respuesta no duplica creaciones, abonos ni entregas. Una huella del contenido detecta modificaciones hechas desde la web o desde otro equipo. Los conflictos no se sobrescriben automáticamente: en Pendientes se comparan los datos actuales y el cambio local, y se confirma el reintento o se descartan los cambios locales de esa reserva. Un error de validación se puede corregir editando el borrador; las operaciones de otras reservas siguen enviándose.

Diagnóstico muestra batería/carga, red, última comunicación correcta, última sincronización, permisos de ubicación, GPS, cambios pendientes, conflictos y errores. Ese diagnóstico también se incluye en el registro horario del terminal y se presenta en `rmt.php`. Los terminales con APK anterior mantienen sus ubicaciones y muestran diagnóstico no disponible hasta que envían uno nuevo.

Desplegar adicionalmente `reservas_movil_api.php`, `reservas_movil_sync.php`, la versión nueva de `reservas_movil_sesion.php`, `reservas_movil_entrega.php` y `reservas_movil_telemetria.php`; ejecutar `php migrations/add_reservas_movil_sync.php`. Se mantienen sesión administrativa, CSRF y el ámbito de empresa/sucursal. No requiere API keys nuevas ni nuevos cron. Mantener la misma firma al actualizar.

Comprobaciones adicionales:

```bash
php tests/reservas_movil_sync_test.php
python3 tests/run_reservas_offline_host.py --json /ruta/a/json-20240303.jar
```

La prueba PHP usa tablas temporales. La prueba de host ejecuta los archivos de producción `OfflineStore.java` y `SyncManager.java` contra SQLite real; adapta las interfaces Android y simula el transporte, sin tocar datos reales. Reutiliza las pruebas Android de creación/edición encadenadas, pérdida de respuesta tras guardar, reapertura, conflictos, separación de cuenta y conservación de pendientes al salir. La biblioteca JSON solo se usa en estas pruebas del host y no se incorpora como dependencia nueva a la APK.

Las pruebas Android añaden esos casos al ejecutor `AccessInstrumentation`, con preferencias y base de datos separadas. Se han compilado, junto con la APK. La prueba completa del formulario, permisos, PIN y batería/GPS en Android necesita un teléfono o emulador disponible.

## Android 16 / API 36: versión 1.8

`compileSdk` y `targetSdk` pasan a 36; `minSdk` permanece en 23 (Android 6). El proyecto usa AGP 8.10.1, Gradle 8.11.1 y JDK 17. El Gradle Wrapper incluido verifica la distribución oficial mediante SHA-256. Configurar `ANDROID_HOME` o un `local.properties` privado apuntando al SDK.

```bash
./gradlew :app:assembleDebug :app:assembleDebugAndroidTest :app:bundleRelease
./gradlew :app:lintDebug
```

La interfaz aplica los márgenes de barras del sistema, recortes de pantalla y teclado cuando Android fuerza el contenido hasta los bordes. El color de los iconos del sistema se adapta al tema claro u oscuro.

El servicio rápido de sincronización solo se solicita mientras la app está visible. Al reiniciar el teléfono o actualizar la APK se registra la tarea periódica, sin arrancar un servicio `dataSync` desde el receptor de arranque. Android 15 o posterior limita el tiempo disponible para ese servicio; `onTimeout` lo detiene y mantiene la tarea programada. El servicio no se reinicia automáticamente para intentar eludir ese límite. La frecuencia de las comprobaciones en segundo plano depende de los permisos, la batería y las cuotas de Android y no garantiza una consulta por minuto durante todo el día.

La tarea periódica no se vuelve a programar en cada apertura si ya tiene la configuración vigente; conserva sus plazos y utiliza espera creciente después de fallos. Cuando Android detiene una tarea, se interrumpe el trabajador y la cola deja de enviar nuevas operaciones. Los resultados ya aceptados se conservan y los restantes se reanudan por su identificador estable, sin duplicados. La prueba SQLite de host incluye una interrupción entre dos operaciones y su posterior recuperación.

El AAB de `app/build/outputs/bundle/release/app-release.aab` se genera para revisar el empaquetado. Todavía no tiene configurada una firma de producción. Subir a API 36 no completa por sí solo la preparación para Google Play: siguen pendientes la firma y las adaptaciones de distribución, permisos y privacidad descritas para esa publicación. La APK de descarga directa conserva la firma de las instalaciones actuales.

Validación adicional en Android 15/16: calendario, PIN y formulario con barras/teclado visibles, retorno tras reiniciar, tarea cancelada por pérdida de red y agotamiento del cupo de `dataSync`. La compilación y las pruebas de cola se pueden ejecutar aquí; la validación de interfaz y callbacks del sistema necesita un teléfono o emulador Android disponible.

Comprobaciones de la migración API 36: APK, APK de pruebas y AAB generados; `lintDebug` con 0 errores y 29 avisos de mantenimiento (principalmente textos en recursos y escrituras persistentes de preferencias). La cola se probó contra SQLite real, incluida la reanudación tras una interrupción entre operaciones. La firma de la APK coincide con la versión 1.7.

La versión 1.9 conserva API 36 y muestra únicamente «Sincronizando...» en el texto de la notificación de sincronización.
