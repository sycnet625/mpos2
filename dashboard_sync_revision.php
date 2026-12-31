<?php
if (!isset($syncEsc,$syncToken,$sync) || ($_SESSION['admin_logged_in'] ?? false) !== true) return;
?>
<section class="border rounded p-3 mb-3">
    <h3 class="h5">Revisión y sincronización manual</h3>
    <?php if ($sync['rol'] === 'lan'): ?>
        <?php
        $tiposSync = pos_sync_opciones_subida() + ['venta'=>'Tickets y devoluciones','kardex'=>'Movimientos de inventario',
            'imagen_parte'=>'Bloques de fotos',
            'despacho'=>'Despachos','recepcion'=>'Recepciones de traslados','catalogo'=>'Fichas de productos','precio'=>'Precios de sucursal'];
        $faltantesSync = $revisionSync['ausentes_en_central'] ?? [];
        $manualPendiente = (int)($controlSync['solicitud'] ?? 0) > (int)($controlSync['atendida'] ?? 0);
        ?>
        <div class="d-flex flex-wrap gap-2 mb-2">
            <form method="post" action="pos_sync_admin.php">
                <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                <button class="btn btn-outline-primary" name="accion" value="revisar_pendientes">Revisar pendientes</button>
            </form>
            <form method="post" action="pos_sync_admin.php">
                <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                <button class="btn btn-primary" name="accion" value="forzar_sincronizacion">Sincronizar ahora</button>
                <?php if ($faltantesSync): ?>
                    <label class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" name="reenviar_ausentes" value="1">
                        Reenviar también los <?= count($faltantesSync) ?> eventos confirmados que faltan en el central
                    </label>
                <?php endif; ?>
            </form>
        </div>
        <p class="small mb-2">La tarea programada de la LAN recoge la solicitud manual en alrededor de un minuto si está activa.</p>
        <?php if (PHP_OS_FAMILY === 'Windows'): ?>
            <p class="small mb-2">En Windows, comprueba la tarea PalWeb-Sync-LAN en el Programador de tareas.</p>
        <?php endif; ?>
        <?php if ($manualPendiente): ?>
            <p class="mb-2" role="status">Solicitud manual pendiente desde <?= $syncEsc($controlSync['solicitada']) ?>.</p>
        <?php elseif (!empty($controlSync['atendida_en'])): ?>
            <p class="mb-2">Última solicitud manual atendida <?= $syncEsc($controlSync['atendida_en']) ?>. Consulta el resultado en el estado del ciclo.</p>
        <?php endif; ?>
        <?php if (is_array($revisionSync)): ?>
            <p class="small mb-2">Última revisión <?= $syncEsc($controlSync['revisado']) ?>. Los totales pueden cambiar mientras las cajas siguen trabajando.</p>
            <?php if ($revisionSync['error']): ?>
                <div class="alert alert-warning"><?= $syncEsc($revisionSync['error']) ?> El resultado solo incluye la cola LAN.</div>
            <?php endif; ?>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead><tr><th scope="col">Dirección</th><th scope="col">Dato</th><th scope="col">Pendientes</th></tr></thead>
                    <tbody>
                    <?php foreach (['envio'=>'LAN → central','descarga'=>'Central → LAN'] as $claveRevision=>$direccion): ?>
                        <?php $gruposSync = $revisionSync[$claveRevision]; ?>
                        <?php foreach ($gruposSync ?? [] as $grupoSync): ?>
                            <tr><td><?= $direccion ?></td><td><?= $syncEsc($tiposSync[$grupoSync['tipo']] ?? $grupoSync['tipo']) ?></td>
                                <td><?= (int)$grupoSync['cantidad'] ?></td></tr>
                        <?php endforeach; ?>
                        <?php if (!$gruposSync): ?>
                            <tr><td><?= $direccion ?></td><td><?= $gruposSync === null ? 'Sin comprobación remota' : 'Sin pendientes' ?></td>
                                <td><?= $gruposSync === null ? '—' : '0' ?></td></tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($revisionSync['ya_en_central'] !== null): ?>
                <p class="small mb-2">De <?= (int)$revisionSync['muestra_pendientes'] ?> pendientes locales revisados,
                    <?= (int)$revisionSync['ya_en_central'] ?> ya constaban en el central. Un ciclo normal recupera esas confirmaciones.</p>
                <p class="small mb-0">De <?= (int)$revisionSync['muestra_confirmados'] ?> confirmaciones locales recientes revisadas,
                    <?= count($faltantesSync) ?> faltaban en el central.</p>
            <?php endif; ?>
        <?php endif; ?>
    <?php else: ?>
        <a href="dashboard.php?revisar_sync=1#tab-sincronizacion" class="btn btn-outline-primary mb-2">Revisar pendientes por sucursal</a>
        <p class="small mb-2">El ciclo manual se inicia en el Dashboard de la sucursal LAN. Aquí puedes ver el último estado que informó cada sucursal.</p>
        <?php if ($revisionCentral): ?>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th scope="col">Sucursal</th><th scope="col">LAN → central informados</th>
                        <th scope="col">Central → LAN desde la posición informada</th><th scope="col">Último contacto</th></tr></thead>
                    <tbody>
                    <?php foreach ($revisionCentral as $filaRevision): ?>
                        <tr><td><?= (int)$filaRevision['sucursal'] ?> <?= $syncEsc($filaRevision['nombre']) ?></td>
                            <td><?= $syncEsc($filaRevision['contacto']['pendientes_informados'] ?? 'Sin reporte') ?></td>
                            <td><?= $syncEsc($filaRevision['publicaciones'] ?? 'Sin posición informada') ?></td>
                            <td><?= $syncEsc($filaRevision['contacto']['ultimo_contacto'] ?? 'Sin contacto') ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php elseif (($_GET['revisar_sync'] ?? '') === '1'): ?>
            <p class="mb-0">Aún no hay sucursales autorizadas.</p>
        <?php endif; ?>
    <?php endif; ?>
</section>
