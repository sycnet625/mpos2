# Actualización de seguridad del POS V3.14

Esta actualización protege el histórico, la presentación de textos, los PIN de
cajeros, los formularios de configuración y la sesión. Los permisos de precios
y las reglas de descuentos no se modifican.

## Instalación y copia LAN

Actualizar la copia completa del código, incluidos `pos_pin_helpers.php`,
`pos_cashier_helpers.php`, `pos_session_api.php` y el service worker. Antes de
abrir el POS actualizado, ejecutar en cada servidor:

```bash
php migrations/widen_pos_cashier_pin.php
```

La migración amplía la columna de PIN y protege los valores existentes en la
base de datos y en `pos.cfg`. Conserva las mismas claves de acceso y los demás
ajustes. Se puede repetir sin cambiar los hashes que ya estaban protegidos.
Necesita permisos para modificar la tabla y escribir `pos.cfg`. No requiere cron.
Después, recargar la aplicación y comprobar que muestra V3.14.

## Sesiones y formularios

El servidor exige autenticación para el histórico JSON y su alternativa HTML.
Las consultas periódicas no actualizan el reloj de actividad. La sesión vence
tras 15 minutos sin actividad y tiene un máximo de 12 horas desde el acceso.

El navegador comunica actividad real mediante POST a
`pos_session_api.php?action=activity`, como máximo una vez por minuto. El bloqueo
envía POST a `pos_session_api.php?action=lock`, revoca la identidad del servidor
y conserva el carrito local. El siguiente PIN espera a que termine el bloqueo
y obtiene un token CSRF nuevo. Estos endpoints no dependen de la base de datos.

Toda modificación de configuración exige el token de la sesión, enviado en
`X-CSRF-Token` o en el campo `csrf_token`. No hay tokens nuevos de integración.

En la configuración antigua, dejar vacío el PIN de una fila existente conserva
su clave. Los cajeros nuevos requieren un PIN nuevo. El formulario ya no devuelve
PIN ni hashes al navegador, y la pantalla duplicada `pos_pos_config.php` redirige
a la configuración mantenida.

## Verificación

```bash
php tests/pos_session_hardening_test.php
php tests/pos_pin_helpers_test.php
php tests/pos_cashier_save_test.php
php tests/pos_pin_storage_db_test.php --db
node tests/pos_session_client_test.cjs
node tests/pos_offline_login_test.cjs
node tests/pos_xss_hardening_test.cjs
node tests/pos_appearance_ui.cjs
```

La prueba con `--db` comprueba la migración y usa una tabla temporal para el alta,
los duplicados y la edición; no modifica los cajeros reales. Las pruebas de
navegador usan datos ficticios y necesitan Chromium/Puppeteer.

## Continuidad offline y LAN: V3.15

La sesión validada localmente ya no intenta renovar una sesión PHP inexistente.
Al volver el servidor, las ventas siguen requiriendo autenticación válida para
sincronizarse; una respuesta de sesión caducada no elimina sus copias pendientes.

La caja verificada se conserva en localStorage e IndexedDB, con empresa,
sucursal y almacén. Se recupera al acceder offline dentro de las últimas
24 horas; un cierre posterior prevalece sobre una copia antigua de caja abierta.
Esto conserva el requisito de acceso previo y no permite abrir una caja nueva
sin servidor.

El arranque utiliza primero el catálogo persistido y consulta después al
servidor LAN cuando está disponible. Así el HTML del service worker no reemplaza
las existencias actualizadas localmente. Al terminar un cobro se espera a guardar
la venta y se limpia también la copia persistida del carrito.

Actualizar la copia completa y recargar para recibir V3.15. IndexedDB mantiene
su versión y sus ventas pendientes: esta revisión no borra las colas ni necesita
otra migración SQL si ya se ejecutó la de V3.14.

```bash
node tests/pos_catalog_boot_test.cjs
node tests/pos_cash_offline_test.cjs
python3 tests/pos_lan_integration_test.py
python3 tests/pos_sync_v2_test.py
```

La integración LAN usa Nginx temporal, PHP y el POS reales. El ensayo offline
usa el navegador, service worker e IndexedDB reales; intercepta todos los POST
con datos ficticios. Comprueba recarga, cobro, bloqueo, recuperación, petición
de PIN al reconectar y confirmación única de cada UUID, sin crear tickets reales.
