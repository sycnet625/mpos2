<?php
if (!isset($syncEsc,$syncToken,$sync,$pdo) || ($_SESSION['admin_logged_in'] ?? false) !== true) return;
require_once __DIR__ . '/pos_sync_fuentes.php';
require_once __DIR__ . '/pos_sync_aportes.php';
$subidas = pos_sync_opciones_subida();
?>
<section class="card card-body mb-3">
    <?php if ($sync['rol'] === 'lan'): ?>
        <h3 class="h5">Qué enviar desde esta LAN al servidor máster</h3>
        <p>Los tickets, el Kardex y los traslados siguen su sincronización habitual. Marca solo las categorías adicionales que quieras compartir.</p>
        <form method="post" action="pos_sync_admin.php">
            <input type="hidden" name="accion" value="configurar_subidas">
            <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
            <?php foreach ($subidas as $tipo=>$etiqueta): ?>
                <label class="form-check mb-1"><input class="form-check-input" type="checkbox" name="subidas[]" value="<?= $syncEsc($tipo) ?>"
                    <?= !empty($sync['subidas'][$tipo]) ? 'checked' : '' ?>> <?= $syncEsc($etiqueta) ?></label>
            <?php endforeach; ?>
            <p class="small mt-2">La primera revisión incluye los productos y cierres existentes de las categorías elegidas. Las estadísticas cubren el día de hoy y los 30 anteriores. Si desmarcas una categoría, sus pendientes quedan en pausa y se conserva lo ya recibido por el máster.</p>
            <button class="btn btn-primary">Guardar qué se sube al máster</button>
        </form>
    <?php else: ?>
        <?php
        try {
            $actividadAportes = pos_sync_select($pdo,"SELECT tipo,COUNT(*) AS recibidos,SUM(estado='revision') AS pendientes,
                MAX(actualizado) AS ultimo FROM pos_sync_aportes WHERE empresa=? GROUP BY tipo ORDER BY tipo",[$EMP_ID]);
            $propuestas = pos_sync_select($pdo,"SELECT sucursal,tipo,referencia,version,datos,motivo FROM pos_sync_aportes
                WHERE empresa=? AND estado='revision' ORDER BY actualizado ASC LIMIT 50",[$EMP_ID]);
            $resumenes = pos_sync_select($pdo,"SELECT sucursal,tipo,referencia,datos,actualizado FROM pos_sync_aportes
                WHERE empresa=? AND tipo IN ('cierre_lan','estadistica_lan') ORDER BY actualizado DESC LIMIT 40",[$EMP_ID]);
            $consultaOk = true;
        } catch (PDOException $e) {
            $consultaOk = false;
            error_log('Dashboard aportes: ' . $e->getMessage());
        }
        ?>
        <h3 class="h5">Aportes de las sucursales al máster</h3>
        <?php if (!$consultaOk): ?>
            <p class="text-muted mb-0">Actualice las tablas de sincronización para consultar los aportes.</p>
        <?php else: ?>
            <?php if ($actividadAportes): ?>
                <div class="table-responsive mb-2">
                    <table class="table table-sm mb-0">
                        <thead><tr><th scope="col">Dato</th><th scope="col">Registros en el máster</th>
                            <th scope="col">Por revisar</th><th scope="col">Última actividad</th></tr></thead>
                        <tbody>
                        <?php foreach ($actividadAportes as $actividad): ?>
                            <tr><td><?= $syncEsc($subidas[$actividad['tipo']] ?? $actividad['tipo']) ?></td>
                                <td><?= (int)$actividad['recibidos'] ?></td><td><?= (int)$actividad['pendientes'] ?></td>
                                <td><?= $syncEsc($actividad['ultimo']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <details <?= $propuestas ? 'open' : '' ?> class="mb-3">
                <summary>Productos, precios y fotos por revisar (<?= count($propuestas) ?> visibles)</summary>
                <?php foreach ($propuestas as $propuesta): ?>
                    <?php
                    $ficha = json_decode($propuesta['datos'],true) ?? [];
                    $sku = $propuesta['referencia'];
                    $tipo = $propuesta['tipo'];
                    $visto = pos_sync_huella_revision($pdo,$EMP_ID,(int)$propuesta['sucursal'],$tipo,$ficha);
                    $actual = match ($tipo) {
                        'catalogo_lan'=>pos_sync_catalogo_ficha($pdo,$EMP_ID,$sku),
                        'precio_lan'=>pos_sync_precio_ficha($pdo,(int)$propuesta['sucursal'],$sku),
                        default=>null,
                    };
                    ?>
                    <div class="border rounded p-2 my-2">
                        <strong><?= $syncEsc($subidas[$tipo] ?? $tipo) ?> · <?= $syncEsc($sku) ?> · Sucursal <?= (int)$propuesta['sucursal'] ?></strong>
                        <p class="mb-2"><?= $syncEsc($propuesta['motivo']) ?></p>
                        <?php if ($tipo === 'imagen_lan'): ?>
                            <?php $archivo = pos_sync_archivo_foto($ficha['codigo'],(string)($ficha['ranura'] ?? 'principal')); ?>
                            <?php if (product_image_pipeline_has_any($archivo)): ?>
                                <figure class="d-inline-block me-3"><img src="image.php?code=<?= rawurlencode($archivo) ?>&amp;w=120"
                                    width="120" loading="lazy" alt="Foto actual"><figcaption>Foto actual</figcaption></figure>
                            <?php endif; ?>
                            <figure class="d-inline-block"><img src="pos_sync_admin.php?foto_aporte=<?= rawurlencode($ficha['huella']) ?>"
                                width="120" loading="lazy" alt="Foto propuesta"><figcaption>Foto propuesta</figcaption></figure>
                        <?php else: ?>
                            <div class="table-responsive"><table class="table table-sm">
                                <thead><tr><th>Campo</th><th>Valor actual en el máster</th><th>Valor que envía la sucursal</th></tr></thead>
                                <tbody>
                                <?php foreach ($ficha as $campo=>$dato): ?>
                                    <tr><td><?= $syncEsc($campo) ?></td>
                                        <td><?= $syncEsc(is_array($actual[$campo] ?? null) ? pos_sync_json($actual[$campo]) : ($actual[$campo] ?? '—')) ?></td>
                                        <td><?= $syncEsc(is_array($dato) ? pos_sync_json($dato) : ($dato ?? '—')) ?></td></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                        <?php endif; ?>
                        <form method="post" action="pos_sync_admin.php" class="d-flex gap-2">
                            <input type="hidden" name="accion" value="resolver_aporte">
                            <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                            <input type="hidden" name="tipo" value="<?= $syncEsc($tipo) ?>">
                            <input type="hidden" name="origen" value="<?= (int)$propuesta['sucursal'] ?>">
                            <input type="hidden" name="referencia" value="<?= $syncEsc($sku) ?>">
                            <input type="hidden" name="version" value="<?= (int)$propuesta['version'] ?>">
                            <input type="hidden" name="visto" value="<?= $syncEsc($visto) ?>">
                            <button class="btn btn-sm btn-primary" name="decision" value="aceptar">Aplicar en el máster</button>
                            <button class="btn btn-sm btn-outline-secondary" name="decision" value="rechazar">Conservar el valor actual</button>
                        </form>
                    </div>
                <?php endforeach; ?>
                <?php if (!$propuestas): ?><p class="small mt-2">No hay propuestas pendientes.</p><?php endif; ?>
            </details>
            <details>
                <summary>Cierres y estadísticas recibidos (últimos 40)</summary>
                <div class="table-responsive"><table class="table table-sm">
                    <thead><tr><th>Sucursal</th><th>Almacén</th><th>Dato</th><th>Resumen</th><th>Recibido</th></tr></thead>
                    <tbody>
                    <?php foreach ($resumenes as $r): ?>
                        <?php $ficha = json_decode($r['datos'],true) ?? []; ?>
                        <tr><td><?= (int)$r['sucursal'] ?></td><td><?= (int)($ficha['id_almacen'] ?? 0) ?></td>
                            <td><?= $syncEsc($subidas[$r['tipo']] ?? $r['tipo']) ?></td><td>
                            <?php if ($r['tipo'] === 'cierre_lan'): ?>
                                <?= $syncEsc($ficha['fecha_cierre'] ?? '') ?> · <?= $syncEsc($ficha['nombre_cajero'] ?? '') ?> ·
                                Sistema <?= $syncEsc($ficha['monto_final_sistema'] ?? '') ?> · Real <?= $syncEsc($ficha['monto_final_real'] ?? '') ?> · Diferencia <?= $syncEsc($ficha['diferencia'] ?? '') ?>
                            <?php else: ?>
                                <?= $syncEsc($ficha['dia'] ?? '') ?> · <?= (int)($ficha['tickets'] ?? 0) ?> tickets · Neto <?= $syncEsc($ficha['neto'] ?? '') ?>
                            <?php endif; ?>
                            <details><summary>Ver datos recibidos</summary><pre class="small"><?= $syncEsc(json_encode($ficha,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></details>
                            </td><td><?= $syncEsc($r['actualizado']) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$resumenes): ?><tr><td colspan="5">Todavía no se han recibido cierres ni estadísticas.</td></tr><?php endif; ?>
                    </tbody>
                </table></div>
            </details>
        <?php endif; ?>
    <?php endif; ?>
</section>
