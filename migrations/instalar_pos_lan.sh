#!/usr/bin/env bash
# Ejecutar en el servidor LAN después de copiar PalWeb y preparar PHP/MariaDB.
set -euo pipefail
umask 077

uso() {
    cat <<'TXT'
Uso:
  sudo bash migrations/instalar_pos_lan.sh --instalar [--root /var/www] [--php-socket /run/php/php8.3-fpm.sock]
  bash migrations/instalar_pos_lan.sh --preparar /tmp/pos-lan-prueba [--root /var/www] [--php-socket /run/php/php8.3-fpm.sock]

--instalar genera los certificados, instala el sitio Nginx y lo recarga.
--preparar genera todo en la carpeta indicada sin modificar servicios ni /etc.
Nombre: pos.lan. IP prevista: 172.17.0.3.
TXT
}

modo=''
destino=''
app_root='/var/www'
php_socket='/run/php/php8.3-fpm.sock'
script_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
while (($#)); do
    case "$1" in
        --instalar) modo='instalar'; shift ;;
        --preparar) modo='preparar'; destino="${2:?Falta la carpeta de preparación}"; shift 2 ;;
        --root) app_root="${2:?Falta la carpeta de PalWeb}"; shift 2 ;;
        --php-socket) php_socket="${2:?Falta el socket PHP-FPM}"; shift 2 ;;
        --help|-h) uso; exit 0 ;;
        *) uso >&2; exit 1 ;;
    esac
done
if [[ -z "$modo" ]]; then uso >&2; exit 1; fi
for ruta in "$app_root" "$php_socket"; do
    if [[ ! "$ruta" =~ ^/[a-zA-Z0-9_./-]+$ ]]; then
        echo 'Las rutas deben ser absolutas y no contener espacios ni caracteres especiales.' >&2
        exit 1
    fi
done
command -v openssl >/dev/null
if [[ "$modo" == 'instalar' ]]; then
    if [[ "$EUID" -ne 0 ]]; then echo 'Ejecuta --instalar con sudo.' >&2; exit 1; fi
    command -v nginx >/dev/null
    command -v systemctl >/dev/null
    command -v php >/dev/null
    [[ -f "$app_root/pos.php" ]] || { echo 'Falta pos.php en la carpeta indicada.' >&2; exit 1; }
    [[ -S "$php_socket" ]] || { echo "No existe el socket PHP-FPM: $php_socket" >&2; exit 1; }
    [[ -d /etc/nginx/sites-available && -d /etc/nginx/sites-enabled ]] || {
        echo 'Se requiere Nginx con sites-available y sites-enabled (Debian/Ubuntu).' >&2; exit 1;
    }
    # Detectar errores existentes antes de añadir el sitio LAN.
    nginx -t
    destino='/etc/palweb/lan'
else
    [[ "$destino" == /* ]] || { echo 'La carpeta de preparación debe ser absoluta.' >&2; exit 1; }
fi

mkdir -p -- "$destino/tls"
chmod 700 "$destino" "$destino/tls"
tls_dir="$destino/tls"
ca_key="$tls_dir/palweb-pos-lan-ca.key"
ca_crt="$tls_dir/palweb-pos-lan-ca.crt"
server_key="$tls_dir/pos.lan.key"
server_crt="$tls_dir/pos.lan.crt"

# La CA se conserva entre ejecuciones para no perder la confianza de las cajas.
if [[ -e "$ca_key" || -e "$ca_crt" ]]; then
    [[ -s "$ca_key" && -s "$ca_crt" ]] || { echo 'CA incompleta: no se regenerará automáticamente.' >&2; exit 1; }
    openssl x509 -in "$ca_crt" -checkend 2592000 -noout || {
        echo 'La CA vence en menos de 30 días. Preparar su reemplazo en las cajas.' >&2; exit 1;
    }
    ca_public="$(openssl x509 -in "$ca_crt" -pubkey -noout)"
    key_public="$(openssl pkey -in "$ca_key" -pubout)"
    [[ "$ca_public" == "$key_public" ]] || { echo 'La clave de la CA no corresponde al certificado.' >&2; exit 1; }
else
    openssl genrsa -out "$ca_key" 3072
    openssl req -x509 -new -sha256 -days 3650 -key "$ca_key" -out "$ca_crt" \
        -subj '/O=PalWeb LAN/CN=PalWeb POS LAN CA' \
        -addext 'basicConstraints=critical,CA:TRUE,pathlen:0' \
        -addext 'keyUsage=critical,keyCertSign,cRLSign' \
        -addext 'subjectKeyIdentifier=hash'
fi

renovar=1
if [[ -s "$server_key" && -s "$server_crt" ]]; then
    server_public="$(openssl x509 -in "$server_crt" -pubkey -noout)"
    key_public="$(openssl pkey -in "$server_key" -pubout)"
    if [[ "$server_public" == "$key_public" ]] \
        && openssl x509 -in "$server_crt" -checkend 2592000 -noout >/dev/null \
        && openssl verify -CAfile "$ca_crt" -verify_hostname pos.lan "$server_crt" >/dev/null 2>&1 \
        && openssl verify -CAfile "$ca_crt" -verify_ip 172.17.0.3 "$server_crt" >/dev/null 2>&1; then
        renovar=0
    fi
fi
if [[ "$renovar" == 1 ]]; then
    if [[ ! -s "$server_key" ]]; then openssl genrsa -out "$server_key" 3072; fi
    cat > "$tls_dir/servidor.ext" <<'TXT'
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=DNS:pos.lan,IP:172.17.0.3
subjectKeyIdentifier=hash
authorityKeyIdentifier=keyid,issuer
TXT
    openssl req -new -sha256 -key "$server_key" -out "$tls_dir/pos.lan.csr" \
        -subj '/O=PalWeb LAN/CN=pos.lan'
    openssl x509 -req -sha256 -days 365 -in "$tls_dir/pos.lan.csr" \
        -CA "$ca_crt" -CAkey "$ca_key" -CAcreateserial \
        -extfile "$tls_dir/servidor.ext" -out "$server_crt.nuevo"
    openssl verify -CAfile "$ca_crt" -verify_hostname pos.lan "$server_crt.nuevo"
    openssl verify -CAfile "$ca_crt" -verify_ip 172.17.0.3 "$server_crt.nuevo"
    mv -- "$server_crt.nuevo" "$server_crt"
fi
chmod 600 "$ca_key" "$server_key"

sed -e "s|__APP_ROOT__|$app_root|g" \
    -e "s|__TLS_DIR__|$tls_dir|g" \
    -e "s|__PHP_SOCKET__|$php_socket|g" \
    "$script_dir/pos-lan/nginx.conf.template" > "$destino/nginx-pos-lan.conf"
install -m 644 "$ca_crt" "$destino/palweb-pos-lan-ca.crt"

if [[ "$modo" == 'instalar' ]]; then
    mkdir -p -- "$app_root/assets/certificados"
    chmod 755 "$app_root/assets/certificados"
    install -m 644 "$ca_crt" "$app_root/assets/certificados/palweb-pos-lan-ca.crt"
    sitio='/etc/nginx/sites-available/pos-lan'
    enlace='/etc/nginx/sites-enabled/pos-lan'
    sitio_anterior=0
    if [[ -e "$sitio" || -L "$sitio" || -e "$enlace" || -L "$enlace" ]]; then
        [[ -f "$sitio" && -L "$enlace" && "$(readlink "$enlace")" == "$sitio" ]] || {
            echo 'Hay una configuración pos-lan ajena al instalador. Revisarla antes de continuar.' >&2; exit 1;
        }
        grep -q '^# Generado por migrations/instalar_pos_lan.sh\.$' "$sitio" || {
            echo 'El sitio pos-lan no pertenece al instalador. Revisarlo antes de continuar.' >&2; exit 1;
        }
        cp -p -- "$sitio" "$destino/nginx-pos-lan.anterior"
        sitio_anterior=1
    fi
    install -m 644 "$destino/nginx-pos-lan.conf" "$sitio"
    if [[ ! -L "$enlace" ]]; then ln -s "$sitio" "$enlace"; fi
    if ! nginx -t; then
        if [[ "$sitio_anterior" == 1 ]]; then
            cp -p -- "$destino/nginx-pos-lan.anterior" "$sitio"
        else
            unlink "$enlace"
            unlink "$sitio"
        fi
        echo 'Configuración rechazada por Nginx. Se restauró el sitio anterior sin recargar.' >&2
        exit 1
    fi
    if [[ ! -f "$destino/pos.cfg.anterior" ]]; then
        install -m 600 "$app_root/pos.cfg" "$destino/pos.cfg.anterior"
    fi
    php "$script_dir/pos-lan/configurar.php" "$app_root/pos.cfg"
    # Permitir que el panel guarde el modo sin dar escritura al directorio web.
    grupo_php="$(stat -c '%G' "$php_socket")"
    chgrp "$grupo_php" "$app_root/pos.cfg"
    chmod 0660 "$app_root/pos.cfg"
    systemctl reload nginx
fi

echo "Preparado para https://pos.lan/pos/ (IP LAN: 172.17.0.3)."
echo "CA pública para las cajas: $destino/palweb-pos-lan-ca.crt"
openssl x509 -in "$ca_crt" -noout -fingerprint -sha256
openssl x509 -in "$server_crt" -noout -dates -ext subjectAltName
if [[ "$modo" == 'instalar' ]]; then
    echo 'Configura el DNS del router o el archivo hosts de cada caja: 172.17.0.3 pos.lan'
    echo 'Descarga e instala como CA de confianza: http://172.17.0.3/assets/certificados/palweb-pos-lan-ca.crt'
    echo 'Repite este comando antes del vencimiento para renovar el certificado conservando la CA.'
else
    echo "Solo preparación: certificados y configuración dentro de $destino; no se modificaron servicios."
fi
