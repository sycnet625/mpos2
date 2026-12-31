<?php
if (($_SESSION['admin_logged_in'] ?? false) !== true || !isset($pdo,$EMP_ID,$SUC_ID,$syncToken)) return;
require_once __DIR__ . '/pos_sync_core.php';
require_once __DIR__ . '/pos_sync_control.php';

$sync = pos_sync_config($pdo);
$syncEsc = static fn($value): string => htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$syncOk = $sync && (int)$sync['empresa'] === $EMP_ID
    && ($sync['rol'] === 'central' || pos_sync_es_origen($EMP_ID,$SUC_ID));
$syncError = '';
if ($syncOk) {
    try {
        if ($sync['rol'] === 'lan') {
            [$filtroSubidas,$tiposPausados] = pos_sync_filtro_subidas($sync);
            $pendientesSync = pos_sync_select($pdo,"SELECT COUNT(*) AS cantidad, MIN(creado) AS antiguo,
                COALESCE(SUM(tipo='venta'),0) AS tickets FROM pos_sync_envios WHERE empresa=? AND sucursal=? AND confirmado IS NULL $filtroSubidas",
                [$EMP_ID,$SUC_ID,...$tiposPausados])[0];
            $pausadosSync = 0;
            if ($tiposPausados) {
                $marcas = implode(',',array_fill(0,count($tiposPausados),'?'));
                $pausadosSync = (int)pos_sync_select($pdo,"SELECT COUNT(*) AS cantidad FROM pos_sync_envios
                    WHERE empresa=? AND sucursal=? AND confirmado IS NULL AND tipo IN ($marcas)",
                    [$EMP_ID,$SUC_ID,...$tiposPausados])[0]['cantidad'];
            }
            $estadoSync = pos_sync_select($pdo,'SELECT * FROM pos_sync_estado WHERE empresa=? AND sucursal=?',[$EMP_ID,$SUC_ID])[0] ?? [];
            $controlSync = pos_sync_control($pdo,$EMP_ID,$SUC_ID);
            $revisionSync = json_decode($controlSync['revision'] ?? 'null',true);
            $enVueloSync = pos_sync_select($pdo,'SELECT eventos FROM pos_sync_en_vuelo WHERE empresa=? AND sucursal=?',[$EMP_ID,$SUC_ID])[0] ?? [];
            $almacenesSync = pos_sync_select($pdo,'SELECT id,nombre FROM almacenes WHERE id_empresa=? AND id_sucursal=?
                AND COALESCE(activo,1)=1 ORDER BY nombre',[$EMP_ID,$SUC_ID]);
        } else {
            $revisionCentral = [];
            if (($_GET['revisar_sync'] ?? '') === '1') {
                foreach ($sync['sucursales'] ?? [] as $id => $permitida) {
                    $contacto = pos_sync_control($pdo,$EMP_ID,(int)$id);
                    $cursor = $contacto['cursor_informado'] ?? null;
                    $publicaciones = $cursor === null ? null : pos_sync_pendientes_publicados($pdo,$EMP_ID,(int)$id,(int)$cursor);
                    $revisionCentral[] = [
                        'nombre'=>$permitida['nombre'] ?? '', 'sucursal'=>$id, 'contacto'=>$contacto,
                        'publicaciones'=>$publicaciones === null ? null : array_sum(array_column($publicaciones,'cantidad'))
                    ];
                }
            }
            $recibosSync = pos_sync_select($pdo,"SELECT sucursal,COUNT(*) AS eventos,SUM(tipo='venta') AS tickets,MAX(recibido) AS ultima
                FROM pos_sync_recibos WHERE empresa=? GROUP BY sucursal",[$EMP_ID]);
            $ticketsSync = pos_sync_select($pdo,'SELECT sucursal,uuid_venta,fecha,total,evento FROM pos_sync_ventas
                WHERE empresa=? ORDER BY fecha DESC,evento LIMIT 20',[$EMP_ID]);
            $saldosSync = pos_sync_select($pdo,'SELECT sucursal,almacen,sku,saldo,recibido FROM pos_sync_saldos
                WHERE empresa=? ORDER BY recibido DESC,sucursal,almacen,sku LIMIT 25',[$EMP_ID]);
        }
        $trasladosSync = $sync['rol'] === 'lan'
            ? pos_sync_select($pdo,'SELECT * FROM pos_sync_traslados WHERE empresa=? AND (origen=? OR destino=?)
                ORDER BY (recibido IS NULL) DESC,despachado DESC,referencia LIMIT 100',[$EMP_ID,$SUC_ID,$SUC_ID])
            : pos_sync_select($pdo,'SELECT * FROM pos_sync_traslados WHERE empresa=?
                ORDER BY (recibido IS NULL) DESC,despachado DESC,referencia LIMIT 100',[$EMP_ID]);
    } catch (PDOException $e) {
        error_log('Dashboard sincronización: ' . $e->getMessage());
        $syncError = 'No se pudo leer la sincronización. Compruebe que las tablas estén instaladas.';
    }
}
?>
<div class="tab-pane fade" id="tab-sincronizacion" role="tabpanel" aria-labelledby="btnTabSincronizacion">
    <h2 class="h4">Sincronización entre servidores</h2>
    <?php if ($syncFlash): ?>
        <div class="alert alert-<?= $syncEsc($syncFlash['clase']) ?>" role="status"><?= $syncEsc($syncFlash['mensaje']) ?></div>
        <?php if (!empty($syncFlash['credencial'])): ?>
            <div class="alert alert-warning">
                <label class="form-label fw-bold" for="syncClaveNueva">Clave para pegar en el Dashboard de la sucursal. Se muestra una sola vez.</label>
                <input id="syncClaveNueva" class="form-control font-monospace" value="<?= $syncEsc($syncFlash['credencial']) ?>" readonly autocomplete="off">
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (!$sync || $syncOk): ?>
        <?php include __DIR__ . '/dashboard_sync_configuracion.php'; ?>
    <?php endif; ?>
    <?php if (!$syncOk): ?>
        <p>La sincronización entre servidores no está configurada para este sitio.</p>
    <?php elseif ($syncError): ?>
        <div class="alert alert-warning" role="status"><?= $syncEsc($syncError) ?></div>
    <?php else: ?>
        <?php if ($sync['rol'] === 'lan'): ?>
            <?php include __DIR__ . '/dashboard_sync_revision.php'; ?>
            <?php include __DIR__ . '/dashboard_sync_aportes.php'; ?>
            <h3 class="h5">Envíos al central</h3>
            <p class="small">Con la tarea programada activa, el ciclo normal es cada hora. Ante un corte, los pendientes se vuelven a comprobar cada cinco minutos.</p>
            <dl class="row mb-3">
                <dt class="col-sm-5">Eventos pendientes</dt><dd class="col-sm-7"><?= (int)$pendientesSync['cantidad'] ?> (<?= (int)$pendientesSync['tickets'] ?> tickets)</dd>
                <?php if ($pausadosSync): ?>
                    <dt class="col-sm-5">Eventos en pausa por configuración</dt><dd class="col-sm-7"><?= $pausadosSync ?></dd>
                <?php endif; ?>
                <dt class="col-sm-5">Pendiente más antiguo</dt><dd class="col-sm-7"><?= $syncEsc($pendientesSync['antiguo'] ?? 'Ninguno') ?></dd>
                <dt class="col-sm-5">Enviados sin confirmación local</dt><dd class="col-sm-7"><?= count((array)json_decode($enVueloSync['eventos'] ?? '[]',true)) ?></dd>
                <dt class="col-sm-5">Último intento</dt><dd class="col-sm-7"><?= $syncEsc($estadoSync['ultimo_intento'] ?? 'Sin intentos') ?></dd>
                <dt class="col-sm-5">Último ciclo sin errores</dt><dd class="col-sm-7"><?= $syncEsc($estadoSync['ultimo_exito'] ?? 'Sin ciclos completados') ?></dd>
                <dt class="col-sm-5">Último envío confirmado</dt><dd class="col-sm-7"><?= $syncEsc($estadoSync['ultima_confirmacion'] ?? 'Sin confirmaciones') ?></dd>
                <dt class="col-sm-5">Posición recibida del central</dt><dd class="col-sm-7"><?= (int)($estadoSync['cursor_remoto'] ?? 0) ?></dd>
            </dl>
            <?php if (!empty($estadoSync['ultimo_error'])): ?>
                <div class="alert alert-warning" role="status"><?= $syncEsc($estadoSync['ultimo_error']) ?></div>
            <?php endif; ?>
            <?php if (!empty($sync['destinos'])): ?>
                <form method="post" action="pos_sync_admin.php" class="card card-body mb-3">
                    <h3 class="h5">Despachar a otra sucursal</h3>
                    <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                    <input type="hidden" name="accion" value="despachar">
                    <input type="hidden" name="referencia" value="<?= bin2hex(random_bytes(16)) ?>">
                    <div class="row g-2">
                        <label class="col-md">Almacén de origen<select name="almacen_origen" class="form-select" required>
                            <?php foreach ($almacenesSync as $alm): ?>
                                <option value="<?= (int)$alm['id'] ?>"><?= $syncEsc($alm['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <label class="col-md">Destino<select name="destino" class="form-select" required>
                            <option value="">Elegir sucursal y almacén</option>
                            <?php foreach ($sync['destinos'] as $sucDestino => $almacenesDestino): ?>
                                <?php foreach ($almacenesDestino as $almDestino): ?>
                                    <option value="<?= (int)$sucDestino ?>:<?= (int)$almDestino ?>">Sucursal <?= (int)$sucDestino ?> · Almacén <?= (int)$almDestino ?></option>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </select></label>
                        <label class="col-md">SKU<input name="sku" class="form-control" maxlength="50" required></label>
                        <label class="col-md">Cantidad<input name="cantidad" type="number" min="0.001" step="0.001" class="form-control" required></label>
                    </div>
                    <p class="small mt-2 mb-2">El despacho descuenta las unidades del origen. Confirma la recepción desde el destino cuando llegue la mercancía.</p>
                    <div><button class="btn btn-primary">Registrar despacho</button></div>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <?php include __DIR__ . '/dashboard_sync_revision.php'; ?>
            <?php include __DIR__ . '/dashboard_sync_aportes.php'; ?>
            <h3 class="h5">Recepción de tickets y saldos de las sucursales</h3>
            <div class="table-responsive mb-3">
                <table class="table table-sm">
                    <caption class="caption-top">Actividad por sucursal</caption>
                    <thead><tr><th>Origen LAN</th><th>Tickets recibidos</th><th>Eventos recibidos</th><th>Última recepción aquí</th></tr></thead>
                    <tbody>
                        <?php foreach ($recibosSync as $rec): ?>
                            <tr><td><?= (int)$rec['sucursal'] ?></td><td><?= (int)$rec['tickets'] ?></td><td><?= (int)$rec['eventos'] ?></td><td><?= $syncEsc($rec['ultima']) ?></td></tr>
                        <?php endforeach; ?>
                        <?php if (!$recibosSync): ?><tr><td colspan="4">Aún no hay envíos confirmados.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <form method="post" action="pos_sync_admin.php" class="card card-body mb-3">
                <h3 class="h5">Publicar catálogo o precios</h3>
                <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                <input type="hidden" name="accion" value="publicar">
                <div class="row g-2">
                    <label class="col-sm-4">SKU<input name="sku" class="form-control" maxlength="50" required></label>
                    <label class="col-sm-6">Qué publicar<select name="destino" class="form-select">
                        <option value="0">Ficha y precios base del producto · Todas las sucursales</option>
                        <?php foreach (array_keys($sync['sucursales'] ?? []) as $destino): ?>
                            <option value="<?= (int)$destino ?>">Precio específico · Sucursal <?= (int)$destino ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <div class="col-sm-2 align-self-end"><button class="btn btn-primary">Publicar</button></div>
                </div>
            </form>
            <div class="table-responsive mb-3">
                <table class="table table-sm">
                    <caption class="caption-top">Últimos 20 tickets de la copia central</caption>
                    <thead><tr><th>Sucursal</th><th>Ticket</th><th>Fecha de venta</th><th>Total</th><th>Datos</th></tr></thead>
                    <tbody>
                    <?php foreach ($ticketsSync as $ticket): ?>
                        <tr><td><?= (int)$ticket['sucursal'] ?></td><td><?= $syncEsc($ticket['uuid_venta']) ?></td>
                            <td><?= $syncEsc($ticket['fecha']) ?></td><td><?= $syncEsc($ticket['total']) ?></td>
                            <td><a href="pos_sync_admin.php?ticket=<?= $syncEsc($ticket['evento']) ?>&amp;origen=<?= (int)$ticket['sucursal'] ?>">Descargar ticket</a></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$ticketsSync): ?><tr><td colspan="5">Aún no hay tickets recibidos.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="table-responsive mb-3">
                <table class="table table-sm">
                    <caption class="caption-top">Últimos 25 saldos informados</caption>
                    <thead><tr><th>Sucursal</th><th>Almacén</th><th>SKU</th><th>Saldo</th><th>Recibido</th></tr></thead>
                    <tbody>
                    <?php foreach ($saldosSync as $saldo): ?>
                        <tr><td><?= (int)$saldo['sucursal'] ?></td><td><?= (int)$saldo['almacen'] ?></td><td><?= $syncEsc($saldo['sku']) ?></td>
                            <td><?= $syncEsc($saldo['saldo']) ?></td><td><?= $syncEsc($saldo['recibido']) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$saldosSync): ?><tr><td colspan="5">Aún no hay saldos informados.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-sm">
                <caption class="caption-top">Traslados entre sucursales · Últimos 100</caption>
                <thead><tr><th>Referencia</th><th>Origen</th><th>Destino</th><th>SKU</th><th>Cantidad</th><th>Recepción</th></tr></thead>
                <tbody>
                <?php foreach ($trasladosSync as $traslado): ?>
                    <tr><td class="small text-break"><?= $syncEsc($traslado['referencia']) ?></td>
                        <td><?= (int)$traslado['origen'] ?> / <?= (int)$traslado['almacen_origen'] ?></td>
                        <td><?= (int)$traslado['destino'] ?> / <?= (int)$traslado['almacen_destino'] ?></td>
                        <td><?= $syncEsc($traslado['sku']) ?></td><td><?= $syncEsc($traslado['cantidad']) ?></td><td>
                        <?php if ($traslado['recibido']): ?>
                            <?= $syncEsc($traslado['recibido']) ?>
                        <?php elseif ($sync['rol'] === 'lan' && (int)$traslado['destino'] === $SUC_ID): ?>
                            <form method="post" action="pos_sync_admin.php">
                                <input type="hidden" name="csrf_token" value="<?= $syncEsc($syncToken) ?>">
                                <input type="hidden" name="accion" value="recibir">
                                <input type="hidden" name="referencia" value="<?= $syncEsc($traslado['referencia']) ?>">
                                <button class="btn btn-sm btn-outline-primary">Confirmar recepción</button>
                            </form>
                        <?php else: ?>
                            En tránsito
                        <?php endif; ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$trasladosSync): ?><tr><td colspan="6">Aún no hay traslados.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
