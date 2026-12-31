# HTTPS local para pos.lan

Destino confirmado: **otra instalación local**, con IP **172.17.0.3** y
nombre **pos.lan**. No se instaló ningún sitio ni certificado en el Nginx
del servidor público.

El instalador genera una CA local autofirmada y un certificado de servidor
para `pos.lan` y `172.17.0.3`. No contacta a ningún emisor externo. La CA dura
diez años; el certificado HTTPS dura un año. Las claves privadas quedan en
`/etc/palweb/lan/tls/`, fuera de `/var/www`, con permisos restringidos.

## Instalar en el servidor local

Primero copiar el sistema a `/var/www` y preparar MariaDB, PHP-FPM y Nginx.
El instalador está dirigido a Debian/Ubuntu con los servicios ya activos;
no descarga paquetes ni instala la base de datos.

Ejecutar **en el servidor de la LAN**:

```bash
cd /var/www
sudo bash migrations/instalar_pos_lan.sh --instalar
```

Si PHP-FPM usa otra versión o ruta:

```bash
sudo bash migrations/instalar_pos_lan.sh --instalar --php-socket /run/php/php8.4-fpm.sock
```

El instalador valida Nginx, genera los certificados, añade el sitio
`/etc/nginx/sites-available/pos-lan`, lo habilita en `sites-enabled`, valida
de nuevo y recarga Nginx. Conserva los demás sitios. No asigna direcciones
IP, no modifica el DNS y no instala confianza en las cajas automáticamente.

Activa el modo solo LAN en PHP y en la copia local de `pos.cfg`, y ajusta
`website` y la base de QR a `https://pos.lan`. Conserva los demás ajustes.
Guarda la configuración anterior en `/etc/palweb/lan/pos.cfg.anterior`,
con acceso restringido. Las siguientes ejecuciones mantienen esa copia.

También se puede activar desde **Configuración → Servidor LAN** con una
sesión administradora. Escribe `https://pos.lan` como dirección del servidor
y guarda. El servidor atiende la aplicación y la base de datos; cada PC de
caja abre `https://pos.lan/pos/` en su navegador. Al desactivar la opción,
la configuración web y QR anteriores se restauran cuando todavía contienen
la dirección LAN aplicada por esta pantalla. Al cambiar el modo, recarga el
POS abierto en cada caja.

Desde el PIN o la cabecera del POS, pulsa **Elegir nombre de caja**.
El nombre se guarda en el navegador en cualquier modo. En modo LAN se
envía al servidor cuando hay conexión. En **Configuración → Servidor LAN** se puede consultar el nombre,
la IP y la última actividad de cada navegador que abrió el POS. Se marca
como reciente la actividad de los últimos tres minutos. Identificar la
caja de esta manera no cambia la caja contable ni el almacén.

Con el modo activo, el POS y las páginas del sistema que comparten la
navegación muestran un indicador grande amarillo con texto negro «MODO LAN».
El indicador ocupa el botón flotante y este sigue abriendo el menú. El modo
también hace que las funciones que no están disponibles sin WAN se omitan o
se señalen como locales; no sustituye el acceso de las cajas al servidor LAN.

Si la configuración nueva no supera `nginx -t`, restaura el sitio anterior
y no recarga el servicio. Las sucesivas ejecuciones conservan la misma CA
y solo renuevan el certificado HTTPS si falta, es inválido o vence dentro
de los próximos 30 días.

Para preparar archivos sin instalar ni recargar servicios:

```bash
bash migrations/instalar_pos_lan.sh --preparar /tmp/pos-lan-preparado
```

Este último modo genera claves de prueba en la carpeta indicada. No se
deben copiar esas claves dentro de la carpeta web ni incorporarlas a Git.
La instalación definitiva genera sus propias claves y su propia CA.

## Resolver el nombre desde las cajas

Crear en el DNS del router un registro local:

```text
pos.lan → 172.17.0.3
```

También se puede añadir esta línea al archivo `hosts` de cada equipo:

```text
172.17.0.3 pos.lan
```

En Windows se encuentra en
`C:\Windows\System32\drivers\etc\hosts`, y en Linux en `/etc/hosts`.
Modificar solamente el archivo del servidor no configura el nombre en las
cajas. El DNS local debe responder sin salida a internet.

La IP debe ser alcanzable desde las cajas por los puertos 80 y 443. Si
`172.17.0.3` es una dirección interna de Docker, comprobar que la red de las
cajas tenga una ruta hacia ella; su existencia dentro del contenedor no
demuestra acceso desde el resto de la LAN.

## Instalar confianza en cada caja

Después de ejecutar el instalador, descargar la **CA pública** desde:

```text
http://172.17.0.3/assets/certificados/palweb-pos-lan-ca.crt
```

La misma CA queda en el servidor local en:

```text
/var/www/assets/certificados/palweb-pos-lan-ca.crt
```

Instalar ese archivo como autoridad de certificación raíz de confianza.
En Windows, importar en «Entidades de certificación raíz de confianza» del
equipo. Si el navegador usa un almacén de certificados independiente,
importarlo también en sus autoridades y habilitar confianza para sitios
web. Comprobar la huella SHA-256 mostrada por el instalador.

Solo se distribuye el archivo `.crt` público. Las claves `.key` permanecen
en el servidor local. No basta con saltar la advertencia del navegador:
para las funciones PWA se necesita un origen que el navegador considere
seguro, según los [requisitos de contextos seguros de MDN](https://developer.mozilla.org/en-US/docs/Web/Security/Defenses/Secure_Contexts).

## Acceso y comprobaciones

Utilizar siempre el mismo nombre en las cajas:

```text
https://pos.lan/pos/
```

HTTP redirige a HTTPS con ese nombre. El certificado también contiene la
IP indicada, pero usar un único origen evita dividir sesiones y colas
locales entre nombre e IP.

En el servidor LAN, sin necesitar que su propio DNS ya esté preparado:

```bash
curl --noproxy '*' --cacert /etc/palweb/lan/palweb-pos-lan-ca.crt --resolve pos.lan:443:127.0.0.1 'https://pos.lan/pos.php?netcheck=1'
```

Debe responder JSON con `pong: true`, sin usar `-k`. Después, desde cada
caja, comprobar el acceso sin advertencias TLS y, en la consola del
navegador:

```javascript
window.isSecureContext
```

Debe devolver `true`. Probar también el POS con la salida WAN desconectada
y mantener el servidor LAN encendido. Revisar en Configuración de esta
copia local `website` y la URL base del QR de tickets para que apunten a
`https://pos.lan`, especialmente para enlaces producidos por tareas CLI.

Durante los últimos 30 días de vigencia del certificado HTTPS, repetir el
comando `--instalar` para renovarlo con la misma CA. No requiere internet
ni volver a instalar la CA en las cajas.

## Validación del instalador

```bash
python3 tests/pos_lan_tls_test.py
```

La prueba genera certificados en una carpeta temporal, valida nombre e
IP, comprueba permisos de las claves y conservación de la CA, y ejecuta
`nginx -t` contra una configuración aislada. No instala el sitio ni
recarga el servidor actual. El acceso desde las cajas debe comprobarse
después de instalar en el equipo local definitivo.

## Comprobación automatizada de la carga

```bash
python3 tests/pos_lan_integration_test.py
php tests/red_local_test.php
```

La integración usa el POS y PHP-FPM reales con un Nginx temporal por
loopback. Abre un navegador vacío, simula ausencia de internet y bloquea
peticiones externas. No modifica el Nginx público ni realiza ventas.

Consultar el [estado actualizado de dependencias y pruebas](auditoria-lan-sin-internet.md).
