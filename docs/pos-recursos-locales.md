# POS y reportes: recursos locales

Los gráficos usan `assets/js/chart.umd.js` (Chart.js 4.4.8) y
`assets/js/chartjs-plugin-datalabels.min.js` (2.0.0). Se conservan las
cabeceras de licencia de las distribuciones oficiales de jsDelivr.
Las páginas ya no descargan estas librerías del CDN.

Las fuentes Roboto, Orbitron y Audiowide se sirven desde
`assets/fonts/pos-fonts.css`, con sus archivos TTF en el mismo directorio.
El reloj digital conserva Rajdhani desde `assets/fonts/local-fonts.css`.
Los sonidos reutilizan los MP3 existentes en `assets/audio/`.

Las pantallas `customer_display.php`, `cds.php` y `clientes.php` generan
el QR en el navegador con `assets/js/qrcode.min.js` y
`assets/js/pos-customer-qr.js`. La URL del pedido ya no se envía a un
generador externo. También se retiró Google Analytics del POS y del
dashboard. Las variantes `posg.php`, `posg2.php` y `api/posg.php` usan
Bootstrap y Font Awesome locales.

## Actualización y operación offline

La interfaz POS pasa a V3.05 y el service worker a la caché
`palweb-pos-v123`. Abrir o recargar el POS con conexión al servidor para
recibir los recursos y el service worker nuevos. No hace falta migración
de base de datos, tokens ni tareas cron.

La pantalla **Configuración → Servidor LAN** permite activar el modo y
definir su origen HTTPS, por defecto `https://pos.lan`. La opción conserva
las direcciones web y QR previas para restaurarlas al apagar LAN. Cuando
está activo, el POS y las páginas con menú muestran el indicador amarillo
«MODO LAN» en el área del botón flotante; el menú mantiene su apertura por
clic, Enter o espacio. Las cajas siguen usando el servidor compartido por
la LAN y cada navegador necesita confiar en la CA local para HTTPS/PWA.

- Cada navegador necesita haber cargado el POS y sus recursos, y cada
  cajero debe haber iniciado sesión con éxito para guardar su verificador
  local. No se guarda el PIN en texto plano.
- Un fallo de transporte, tiempo de espera o indisponibilidad del servidor
  permite comprobar el PIN local incluso si `navigator.onLine` sigue en
  `true`. Un rechazo explícito de PIN, CSRF o límite de intentos no permite
  esa alternativa.
- El acceso offline mantiene la empresa, sucursal y almacén del catálogo
  abierto. No ofrece cambiar de almacén ni intenta recargar el catálogo
  desde una sesión de servidor que no se pudo autenticar.
- La sincronización requiere recuperar acceso al servidor y puede pedir
  autenticación. No borrar los datos del navegador: contienen ventas
  pendientes. Esta actualización no borra IndexedDB ni la cola de ventas.
- Servir las librerías en local no convierte los reportes en consultas
  offline. Sus datos y operaciones siguen necesitando el servidor. El
  service worker prepara el POS y sus recursos, no todas las páginas.
- El inventario local puede quedar desactualizado entre equipos. Esta
  modificación no cambia la resolución de stock al sincronizar. Sigue
  pendiente validar ventas simultáneas desde varias terminales offline.

## Verificación

Se ejecutaron comprobaciones de sintaxis PHP y JavaScript y estas pruebas:

```bash
node tests/pos_offline_login_test.cjs
node tests/pos_lan_connectivity_test.cjs
php tests/config_loader_origin_test.php
node tests/pos_local_assets_test.cjs
node tests/security_browser_test.cjs
node tests/report_progress_test.cjs
```

La prueba del PIN cubre catorce escenarios simulados de conectividad,
rechazos, verificador ausente o inválido y cambio de sucursal. La prueba
de Chromium carga las distribuciones locales reales, dibuja un gráfico
con etiquetas, genera dos imágenes QR y carga fuentes y audio, sin
peticiones externas. Estas pruebas no generan ventas reales ni prueban
conflictos de inventario entre terminales.
