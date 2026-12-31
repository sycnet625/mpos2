#!/usr/bin/env bash
set -euo pipefail
if [ "$(id -u)" -ne 0 ]; then
    echo 'Ejecutar como root para instalar el temporizador y el directorio privado.' >&2
    exit 1
fi
install -d -m 0700 -o root -g root /var/log/palweb/comandas
install -m 0644 /var/www/migrations/palweb-comandas-archivo.service /etc/systemd/system/palweb-comandas-archivo.service
install -m 0644 /var/www/migrations/palweb-comandas-archivo.timer /etc/systemd/system/palweb-comandas-archivo.timer
systemd-analyze verify /etc/systemd/system/palweb-comandas-archivo.service /etc/systemd/system/palweb-comandas-archivo.timer
systemctl daemon-reload
systemctl enable --now palweb-comandas-archivo.timer
systemctl list-timers palweb-comandas-archivo.timer --no-pager
