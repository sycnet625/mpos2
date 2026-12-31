"""Verifica el protocolo con tres bases MariaDB temporales sin tocar el sitio."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time

root = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix="palweb-replica-prueba-") as carpeta:
    base = Path(carpeta)
    app = base / "app"
    app.mkdir()
    datos = base / "data"
    socket = base / "maria.sock"
    usuario = ["--user=root"] if os.geteuid() == 0 else []
    subprocess.run(
        ["mariadb-install-db", "--no-defaults", f"--datadir={datos}", "--skip-test-db", *usuario],
        check=True, stdout=subprocess.DEVNULL,
    )
    for archivo in ["pos_sync_core.php", "pos_sync_cliente.php", "pos_sync_operaciones.php",
                   "pos_sync_central.php", "kardex_engine.php", "dashboard_sincronizacion.php",
                   "pos_sync_red.php", "pos_sync_configuracion.php", "dashboard_sync_configuracion.php",
                   "pos_sync_control.php", "dashboard_sync_revision.php", "pos_sync_fuentes.php",
                   "pos_sync_aportes.php", "product_image_pipeline.php", "dashboard_sync_aportes.php"]:
        shutil.copyfile(root / archivo, app / archivo)
    (app / "tests").mkdir()
    shutil.copyfile(root / "tests/pos_sync_v2_test.php", app / "tests/pos_sync_v2_test.php")
    (app / "db.php").write_text("<?php // La prueba inyecta conexiones aisladas.\n")
    (app / ".sync-test-fixture").touch()
    with (base / "maria.log").open("w+") as log:
        mariadb = subprocess.Popen(
            ["mariadbd", "--no-defaults", "--skip-networking", f"--datadir={datos}",
             f"--socket={socket}", f"--pid-file={base}/maria.pid", *usuario], stdout=log, stderr=log,
        )
        try:
            sql = ["mariadb", "--no-defaults", f"--socket={socket}", "-u", "root", "-e"]
            for _ in range(100):
                if socket.exists() and subprocess.run(
                    [*sql, "SELECT 1"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL
                ).returncode == 0:
                    break
                if mariadb.poll() is not None:
                    raise RuntimeError((base / "maria.log").read_text()[-2000:])
                time.sleep(.1)
            else:
                raise RuntimeError("MariaDB temporal no disponible")
            subprocess.run([*sql, "CREATE DATABASE sucursal_a; CREATE DATABASE sucursal_b; CREATE DATABASE central"], check=True)
            cfg = base / "sync-test.json"
            for fase, sucursal, destinos in [("origen", 2, {"3": [9]}), ("destino", 3, {"2": [7]}),
                                             ("confirmacion", 2, {"3": [9]}), ("central", 0, {})]:
                cfg.write_text(json.dumps({"rol": "central" if fase == "central" else "lan", "empresa": 1,
                                           "sucursal": sucursal, "destinos": destinos}))
                subprocess.run(
                    ["php", str(app / "tests/pos_sync_v2_test.php"), fase], cwd=app, check=True,
                    env={**os.environ, "SYNC_TEST_SOCKET": str(socket), "PALWEB_SYNC_CONFIG": str(cfg)},
                )
        finally:
            if mariadb.poll() is None:
                mariadb.terminate()
                mariadb.wait(timeout=10)
