"""Probar TLS LAN en /tmp, sin instalar ni recargar el Nginx del equipo."""
from pathlib import Path
import hashlib
import json
import stat
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]


def ejecutar(*args):
    resultado = subprocess.run(args, cwd=ROOT, text=True, capture_output=True)
    if resultado.returncode:
        raise RuntimeError(resultado.stdout + resultado.stderr)
    return resultado.stdout + resultado.stderr


with tempfile.TemporaryDirectory(prefix="palweb-lan-tls-") as temporal:
    carpeta = Path(temporal)
    destino = carpeta / "preparado"
    ejecutar("bash", "-n", "migrations/instalar_pos_lan.sh")
    ejecutar("bash", "migrations/instalar_pos_lan.sh", "--preparar", str(destino))
    tls = destino / "tls"
    ca = tls / "palweb-pos-lan-ca.crt"
    certificado = tls / "pos.lan.crt"
    huella_ca = hashlib.sha256(ca.read_bytes()).hexdigest()
    huella_servidor = hashlib.sha256(certificado.read_bytes()).hexdigest()
    ejecutar("openssl", "verify", "-CAfile", str(ca), "-verify_hostname", "pos.lan", str(certificado))
    ejecutar("openssl", "verify", "-CAfile", str(ca), "-verify_ip", "172.17.0.3", str(certificado))
    ejecutar("openssl", "verify", "-CAfile", str(ca), str(ca))
    for nombre in ("palweb-pos-lan-ca.key", "pos.lan.key"):
        assert stat.S_IMODE((tls / nombre).stat().st_mode) == 0o600
    assert stat.S_IMODE(tls.stat().st_mode) == 0o700
    assert (destino / "palweb-pos-lan-ca.crt").read_bytes() == ca.read_bytes()
    assert b"PRIVATE KEY" not in ca.read_bytes()

    # Una segunda ejecución conserva los certificados y la confianza existente.
    ejecutar("bash", "migrations/instalar_pos_lan.sh", "--preparar", str(destino))
    assert hashlib.sha256(ca.read_bytes()).hexdigest() == huella_ca
    assert hashlib.sha256(certificado.read_bytes()).hexdigest() == huella_servidor

    sitio = (destino / "nginx-pos-lan.conf").read_text()
    assert "__" not in sitio
    assert "server_name pos.lan 172.17.0.3;" in sitio
    assert "return 301 https://pos.lan$request_uri;" in sitio
    assert sitio.count("fastcgi_param PALWEB_SOLO_LAN 1;") == 3
    # Configurar exclusivamente una copia temporal y preservar los demás datos.
    config = carpeta / "pos.cfg"
    config.write_text(json.dumps({"website": "https://sitio-publico.example", "dato_conservado": "valor de prueba"}))
    config.chmod(0o640)
    ejecutar("php", "migrations/pos-lan/configurar.php", str(config))
    local = json.loads(config.read_text())
    assert local["solo_lan"] is True and local["website"] == "https://pos.lan"
    assert local["ticket_qr_url_base"] == "https://pos.lan"
    assert local["dato_conservado"] == "valor de prueba"
    assert stat.S_IMODE(config.stat().st_mode) == 0o640
    # Validar la configuración en aislamiento, con todos los logs dentro de /tmp.
    sitio = sitio.replace("/var/log/nginx/pos-lan_access.log", str(carpeta / "access.log"))
    sitio = sitio.replace("/var/log/nginx/pos-lan_error.log", str(carpeta / "error.log"))
    (carpeta / "sitio.conf").write_text(sitio)
    principal = carpeta / "nginx.conf"
    principal.write_text(
        f"error_log stderr;\npid {carpeta}/nginx.pid;\nevents {{}}\n"
        f"http {{ access_log off; include /etc/nginx/mime.types; include {carpeta}/sitio.conf; }}\n"
    )
    ejecutar("nginx", "-t", "-p", str(carpeta) + "/", "-c", str(principal))
    print("TLS LAN correcto: CA autofirmada, SAN pos.lan e IP, claves privadas, repetición y sintaxis Nginx.")
