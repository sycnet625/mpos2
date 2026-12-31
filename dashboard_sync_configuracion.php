<?php
if (!isset($syncEsc,$syncToken,$EMP_ID,$SUC_ID) || ($_SESSION['admin_logged_in'] ?? false) !== true) return;
$syncRol = $sync['rol'] ?? '';
$syncUrl = $sync['url_central'] ?? '';
$syncNombre = $sync['nombre'] ?? '';
if ($syncRol) {
    $syncEtiqueta = $syncNombre !== '' ? $syncNombre : ($syncRol === 'lan' ? "Sucursal $SUC_ID" : 'Servidor central');
    $syncOrigen = $syncRol === 'lan' ? "$syncEtiqueta · servidor LAN" : 'Servidores LAN autorizados';
    $syncDestino = $syncRol === 'lan' ? ($syncUrl ?: 'Servidor central por configurar') : "$syncEtiqueta · servidor central";
    ?>
    <div class="border rounded p-3 mb-3">
        <p class="mb-2"><strong>Estás en <?= $syncRol === 'lan' ? 'el servidor LAN' : 'el servidor central de internet' ?></strong>
            · <?= $syncEsc($syncEtiqueta) ?> · Empresa <?= (int)$EMP_ID ?><?= $syncRol === 'lan' ? ' · Sucursal ' . (int)$SUC_ID : '' ?></p>
        <?php if ($syncRol === 'central'): ?>
            <p class="mb-2 text-break">Dirección para configurar en las sucursales: <code><?= $syncEsc($syncUrl ?: 'Configure la URL pública') ?></code></p>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead><tr><th scope="col">Origen</th><th scope="col">Destino</th><th scope="col">Datos</th></tr></thead>
                <tbody>
                    <tr><td><?= $syncEsc($syncOrigen) ?></td><td class="text-break"><?= $syncEsc($syncDestino) ?></td><td>Tickets, pagos, Kardex, traslados y las categorías adicionales activadas en cada LAN</td></tr>
                    <tr><td class="text-break"><?= $syncEsc($syncDestino) ?></td><td><?= $syncEsc($syncOrigen) ?></td><td>Catálogo publicado, precios de la sucursal y traslados que le corresponden</td></tr>
                </tbody>
            </table>
        </div>
    </div>
<?php } ?>

<details class="border rounded p-3 mb-3" <?= !$syncRol ? 'open' : '' ?>>
    <summary class="fw-semibold">Configurar sincronización en este servidor</summary>
    <div class="row g-3 mt-1">
        <?php if ($syncRol !== 'central'): ?>
            <?php
            $syncDestinos = [];
            foreach ($sync['destinos'] ?? [] as $destino=>$almacenes) {
                $syncDestinos[] = $destino . ': ' . implode(', ',$almacenes);
            }
            ?>
            <div class="col-lg">
                <form method="post" action="pos_sync_admin.php" class="card card-body h-100">
                    <h3 class="h5">Servidor LAN · Sucursal <?= (int)$SUC_ID ?></h3>
                    <input type="hidden" name="accion" value="configurar">
                    <input type="hidden" name="rol" value="lan">
                    <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                    <label class="form-label">Nombre de este servidor<input name="nombre" class="form-control" maxlength="80" value="<?= $syncEsc($syncNombre) ?>"></label>
                    <label class="form-label">URL del central<input name="url_central" type="url" class="form-control" maxlength="512"
                        placeholder="https://central.example/pos_sync_api.php" value="<?= $syncEsc($syncUrl) ?>" required></label>
                    <label class="form-label">Clave generada en el central<input type="password" name="clave" class="form-control"
                        autocomplete="new-password" pattern="[0-9a-f]{64}" maxlength="64" <?= empty($sync['clave']) ? 'required' : 'placeholder="Dejar vacío para conservarla"' ?>></label>
                    <label class="form-label">Destinos de traslados
                        <textarea name="destinos" class="form-control" rows="2" maxlength="8192" placeholder="3: 9, 10"><?= $syncEsc(implode("
",$syncDestinos)) ?></textarea>
                    </label>
                    <p class="small">Para cada sucursal de destino, escribe su ID, dos puntos y los IDs de sus almacenes.</p>
                    <div><button class="btn btn-primary">Guardar servidor LAN</button></div>
                </form>
                <?php if ($syncRol === 'lan'): ?>
                    <form method="post" action="pos_sync_admin.php" class="mt-2">
                        <input type="hidden" name="accion" value="probar_conexion">
                        <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                        <button class="btn btn-outline-primary">Probar conexión al central</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($syncRol !== 'lan'): ?>
            <div class="col-lg">
                <form method="post" action="pos_sync_admin.php" class="card card-body h-100">
                    <h3 class="h5">Servidor central · Internet</h3>
                    <input type="hidden" name="accion" value="configurar">
                    <input type="hidden" name="rol" value="central">
                    <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                    <label class="form-label">Nombre de este servidor<input name="nombre" class="form-control" maxlength="80" value="<?= $syncEsc($syncNombre) ?>"></label>
                    <label class="form-label">URL pública para las sucursales<input name="url_central" type="url" class="form-control" maxlength="512"
                        placeholder="https://central.example/pos_sync_api.php" value="<?= $syncEsc($syncUrl) ?>" required></label>
                    <p class="small">Guarda este servidor como central. Después autoriza cada sucursal y copia su clave al servidor LAN correspondiente.</p>
                    <div><button class="btn btn-primary">Guardar servidor central</button></div>
                </form>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($syncRol === 'central'): ?>
        <form method="post" action="pos_sync_admin.php" class="card card-body mt-3">
            <h3 class="h5">Autorizar o actualizar una sucursal LAN</h3>
            <input type="hidden" name="accion" value="autorizar_sucursal">
            <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
            <div class="row g-2">
                <label class="col-md">ID de sucursal<input name="sucursal_sync" type="number" min="1" class="form-control" required></label>
                <label class="col-md">Nombre de la sucursal<input name="nombre_sucursal" maxlength="80" class="form-control"></label>
                <label class="col-md">IDs de almacenes<input name="almacenes_sync" placeholder="7, 8" class="form-control" required></label>
            </div>
            <label class="form-check mt-2"><input type="checkbox" name="rotar_clave" value="1" class="form-check-input"> Reemplazar la clave de una sucursal existente</label>
            <div class="mt-2"><button class="btn btn-primary">Guardar sucursal autorizada</button></div>
        </form>
        <div class="table-responsive mt-3">
            <table class="table table-sm">
                <caption class="caption-top">Sucursales autorizadas en este central</caption>
                <thead><tr><th scope="col">ID</th><th scope="col">Nombre</th><th scope="col">Almacenes autorizados</th></tr></thead>
                <tbody>
                <?php foreach ($sync['sucursales'] ?? [] as $id=>$permitida): ?>
                    <tr><td><?= (int)$id ?></td><td><?= $syncEsc($permitida['nombre'] ?? '') ?></td><td><?= $syncEsc(implode(', ',$permitida['almacenes'] ?? [])) ?></td></tr>
                <?php endforeach; ?>
                <?php if (empty($sync['sucursales'])): ?><tr><td colspan="3">Aún no hay sucursales autorizadas.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</details>
