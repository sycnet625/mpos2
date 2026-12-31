"""Probar la plantilla Nginx LAN con PHP-FPM y el POS reales, sin instalarla."""
from pathlib import Path
import base64
import hashlib
import http.client
import json
import os
import socket
import ssl
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]

def ejecutar(*args, **kwargs):
    result = subprocess.run(args, cwd=ROOT, text=True, capture_output=True, **kwargs)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return result.stdout

def puerto_libre():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]

with tempfile.TemporaryDirectory(prefix='palweb-lan-real-') as directory:
    temp = Path(directory)
    prepared = temp / 'preparado'
    ejecutar('bash', 'migrations/instalar_pos_lan.sh', '--preparar', str(prepared))
    port = puerto_libre()
    site = (prepared / 'nginx-pos-lan.conf').read_text()
    zone = site[:site.index('server {')]
    secure = site[site.index('server {\n    listen 443'):]
    site = zone + secure.replace('listen 443 ssl http2;', f'listen 127.0.0.1:{port} ssl http2;')
    site = site.replace('/var/log/nginx/pos-lan_access.log', str(temp / 'access.log'))
    site = site.replace('/var/log/nginx/pos-lan_error.log', str(temp / 'error.log'))
    (temp / 'site.conf').write_text(site)
    main = temp / 'nginx.conf'
    main.write_text(f'error_log stderr;\npid {temp}/nginx.pid;\nevents {{}}\nhttp {{ access_log off; include /etc/nginx/mime.types; include {temp}/site.conf; }}\n')
    ejecutar('nginx', '-t', '-p', str(temp) + '/', '-c', str(main))
    pem = subprocess.check_output(['openssl', 'x509', '-in', str(prepared / 'tls/pos.lan.crt'), '-pubkey', '-noout'])
    der = subprocess.check_output(['openssl', 'pkey', '-pubin', '-outform', 'DER'], input=pem)
    spki = base64.b64encode(hashlib.sha256(der).digest()).decode()
    log = open(temp / 'nginx-process.log', 'w')
    nginx = subprocess.Popen(['nginx', '-p', str(temp) + '/', '-c', str(main), '-g', 'daemon off; master_process off;'], stdout=log, stderr=log)
    try:
        for attempt in range(50):
            if nginx.poll() is not None:
                raise RuntimeError((temp / 'nginx-process.log').read_text())
            try:
                with socket.create_connection(('127.0.0.1', port), timeout=0.1):
                    break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError('El Nginx temporal no arrancó')
        context = ssl.create_default_context(cafile=str(prepared / 'tls/palweb-pos-lan-ca.crt'))
        def consulta(path):
            with context.wrap_socket(socket.create_connection(('127.0.0.1', port)), server_hostname='pos.lan') as connection:
                connection.sendall(f'GET {path} HTTP/1.1\r\nHost: pos.lan:{port}\r\nConnection: close\r\n\r\n'.encode())
                response = http.client.HTTPResponse(connection)
                response.begin()
                return response.status, response.read()
        status, raw = consulta('/pos.php?netcheck=1')
        assert status == 200 and json.loads(raw)['pong'] is True
        status, raw = consulta('/simple_weather.php')
        assert status == 200 and json.loads(raw)['solo_lan'] is True
        print('TLS verificado con la CA local; endpoint LAN y clima sin servicio exterior correctos.')
        print(ejecutar('node', 'tests/pos_lan_page_test.cjs', env={**os.environ,
            'POS_LAN_TEST_URL': f'https://pos.lan:{port}',
            'POS_LAN_TEST_RESOLVE': '127.0.0.1', 'POS_LAN_TEST_SPKI': spki}), end='')
        print(ejecutar('node', 'tests/pos_offline_browser_test.cjs', env={**os.environ,
            'POS_LAN_TEST_URL': f'https://pos.lan:{port}',
            'POS_LAN_TEST_RESOLVE': '127.0.0.1', 'POS_LAN_TEST_SPKI': spki}), end='')
    finally:
        nginx.terminate()
        try:
            nginx.wait(timeout=10)
        except subprocess.TimeoutExpired:
            nginx.kill()
            nginx.wait()
        log.close()
