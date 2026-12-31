# Estado de PalWeb en LAN sin internet

Destino: **pos.lan → 172.17.0.3**, en otra instalación local.

## Cambios aplicados

- POS principal: acceso por PIN, consulta de stock y sincronización deciden
  según la disponibilidad del servidor, sin exigir internet ni confiar
  exclusivamente en `navigator.onLine`.
- HTTPS: instalador local con CA autofirmada y certificado para el nombre
  y la IP; Nginx público sin cambios.
- Modo LAN: el sitio Nginx local pasa `PALWEB_SOLO_LAN=1` a PHP. El
  instalador también guarda `solo_lan: true`, `website: https://pos.lan`
  y la base de QR local en la copia de `pos.cfg`. Conserva los demás
  ajustes y sus permisos; guarda una copia privada del archivo anterior.
- Push: los avisos se guardan en la BD local y quedan disponibles para
  sus APIs. El modo LAN evita los envíos a proveedores de los navegadores
  y su espera durante ventas, apertura y cierre de caja. Cocina conserva
  sus consultas periódicas al servidor local.
- Clima: en LAN responde inmediatamente con una lectura guardada marcada
  como antigua, o informa que el servicio externo está desactivado.
- Recursos: Chart.js, etiquetas, QR, sonidos, fuentes del POS, reportes,
  catálogos de cakes y dulces, editor de apariencia y Tailwind de
  `dino.php` se sirven en local.
  Se retiró Google Analytics de la tienda normal y premium.
- Mapas de terminales: en LAN se conservan puntos, horas, precisión y
  recorridos, sin descargar teselas externas. No se incluye un mapa de
  calles local; esa cartografía requeriría su propio conjunto de datos.
- El panel de sincronización de agua conserva las coordenadas en LAN.
  El acceso interactivo a Google Maps queda disponible fuera de este modo.
- El indicador del POS muestra el nombre del servidor al que se abrió la
  caja y actualiza su estado según la respuesta del servidor local.
- IA remota y generación remota de imágenes: responden como desactivadas
  en modo LAN. No intentan contactar al proveedor.
- Campañas de WhatsApp programadas: el script PHP sale sin ejecutar las
  campañas en modo LAN.
- Sincronizador legacy: lee el destino y la clave de la configuración
  de `sync_panel.php`, respeta su activación y ya no comprueba Google.
  Esto es distinto de la cola de ventas del POS, que usa el servidor LAN.

## Dependencias que siguen siendo externas

WhatsApp, Facebook, Telegram, búsquedas de imágenes en internet y otros
proveedores remotos necesitan una conexión exterior para sus funciones.
No son necesarios para cargar o cobrar en el POS. La instalación local no
necesita instalar ni arrancar los servicios Node de esas integraciones.
Si se copian tareas cron o servicios externos ya activos, revisarlos y
mantenerlos desactivados en el servidor aislado.

El modo LAN no es un cortafuegos para todas las herramientas del repositorio:
las herramientas opcionales de búsqueda de imágenes y redes sociales
conservan sus proveedores.
La pantalla inicial de `dino.php` carga sus estilos en local. En esta copia
faltan las imágenes del terreno de `assets/tiles/`, una limitación de los
recursos del juego independiente de la conexión.
Tampoco se sustituyen automáticamente URLs externas que un administrador
haya escrito en CSS personalizado, banners o enlaces de contenido.

Las variantes antiguas `posg*.php`, `api/pos.js`, y algunos flujos de tienda
e inventario conservan usos de `navigator.onLine`. La carga comprobada y
las correcciones de caja corresponden al POS principal **/pos/**,
servido por `pos.php` y `pos1.js`.

## Prueba real de carga realizada aquí

Se arrancó un Nginx temporal en un puerto libre de loopback con la plantilla
LAN, los archivos PHP reales del sistema y PHP-FPM existente. No se instaló
el sitio ni se recargó el Nginx público.

El certificado se verificó mediante la CA local, incluyendo el nombre
`pos.lan`, sin desactivar la validación TLS en esa comprobación. También se
comprobaron `netcheck` y el endpoint de clima en modo LAN.

En Chromium, con perfil vacío y `navigator.onLine=false`, se bloquearon
peticiones exteriores. Resultado:

| Comprobación | Resultado |
| --- | --- |
| Carga de /pos/ | HTTP 200 |
| Recursos locales observados desde la página | 32 |
| Intentos de peticiones exteriores desde la página | 0 |
| Recursos estáticos ausentes | 0 |
| Errores JavaScript | 0 |
| Teclado PIN | Visible, 12 botones y controlador real cargado |
| Servidor disponible pese a señal de internet falsa | Sí |
| Contexto seguro y Web Crypto | Sí |
| IndexedDB inicializada | Sí |
| Service worker controlando la página | Sí |
| Solicitudes que modifican datos | Ninguna; la prueba solo permite GET/HEAD |

La excepción de certificados de Chromium se limitó a la clave pública del
certificado temporal de prueba. La verificación TLS independiente sí usó
la CA. En las cajas reales hay que instalar la CA como confiable.

También pasaron pruebas de catorce escenarios de PIN, stock y cola de
ventas con transporte simulado, siete casos de URLs locales, política LAN,
fuentes y gráficos locales, QR y audio, seguridad offline/CSRF y mapa de
terminales. Estas pruebas no registraron ventas de negocio.

```bash
python3 tests/pos_lan_integration_test.py
python3 tests/pos_lan_tls_test.py
node tests/pos_lan_page_test.cjs
node tests/pos_offline_login_test.cjs
node tests/pos_lan_connectivity_test.cjs
node tests/pos_local_assets_test.cjs
php tests/red_local_test.php
php tests/config_loader_origin_test.php
```

El test `pos_lan_page_test.cjs` accede a `https://pos.lan` por defecto;
requiere acceso a ese nombre, la CA confiable y Puppeteer/Chromium para
pruebas. Los otros dos tests Python preparan servidores o certificados
solo en carpetas temporales.

## Pendiente en el equipo definitivo

Se intentó consultar `172.17.0.3:443` directamente desde este servidor,
pero la conexión agotó el tiempo de espera. Por tanto, no se ha comprobado
la instalación privada desde aquí.

Después de copiar los cambios, ejecutar el [instalador local](instalacion-pos-lan.md),
configurar DNS/hosts en las cajas e instalar su CA. Desde una caja de esa
LAN, verificar:

1. `https://pos.lan/pos/` abre sin advertencias de certificado.
2. Con WAN desconectada y navegador sin caché previa, el POS carga y permite
   autenticar contra el servidor LAN.
3. Abrir caja, registrar una venta de prueba autorizada, consultar su
   reporte, recibir la comanda y cerrar caja.
4. Confirmar desde una segunda caja que ambas ven la misma venta y stock.

La BD usa socket Unix o 127.0.0.1. Hay que copiar también base de datos,
`vendor/`, recursos e imágenes, e instalar previamente las extensiones PHP
y binarios PDF necesarios. El instalador TLS no descarga esas dependencias.
