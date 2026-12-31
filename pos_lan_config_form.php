<?php
// Formulario compartido por las dos pantallas de configuración del POS.
if (!isset($currentConfig, $lanCsrfToken)) { http_response_code(404); return; }
$lanActiva = palweb_solo_lan();
try {
    $lanBase = pos_lan_validar_url((string)($currentConfig['lan_url_base'] ?? 'https://pos.lan'));
} catch (InvalidArgumentException $e) {
    $lanBase = 'https://pos.lan';
}
$lanFormAction = $lanFormAction ?? 'pos_config2.php?tab=lan';
$lanEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<form method="post" action="<?= $lanEscape($lanFormAction) ?>" data-lan-config>
    <input type="hidden" name="form_action" value="save_lan_config">
    <input type="hidden" name="active_tab" value="lan">
    <input type="hidden" name="csrf_token" value="<?= $lanEscape($lanCsrfToken) ?>">
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span><i class="fas fa-network-wired me-2"></i>Servidor local y cajas por LAN</span>
            <span class="badge <?= $lanActiva ? 'bg-warning text-dark fs-5 p-3 border border-dark' : 'bg-secondary' ?>" data-lan-status><?= $lanActiva ? 'Modo LAN activado' : 'Modo LAN desactivado' ?></span>
        </div>
        <div class="card-body">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="soloLan" name="solo_lan" value="1" <?= $lanActiva ? 'checked' : '' ?> aria-describedby="soloLanAyuda">
                <label class="form-check-label fw-bold" for="soloLan">Activar modo LAN sin internet</label>
            </div>
            <p id="soloLanAyuda" class="text-muted">Actívalo en la configuración del servidor local. Se aplica a todas las cajas que se conecten a este servidor. Después de guardar, recarga el POS en las cajas abiertas.</p>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="border rounded p-3 h-100"><i class="fas fa-server me-2"></i><strong>PC del servidor</strong><br><span class="text-muted">Nginx, PHP y MySQL permanecen encendidos en esta PC. Dirección prevista: pos.lan · 172.17.0.3.</span></div>
                </div>
                <div class="col-md-6">
                    <div class="border rounded p-3 h-100"><i class="fas fa-desktop me-2"></i><strong>PC de la caja</strong><br><span class="text-muted">Abre el POS en su navegador y se conecta al servidor por la misma red local.</span></div>
                </div>
            </div>
            <label class="form-label fw-semibold" for="lanUrlBase">Dirección HTTPS del servidor LAN</label>
            <input type="url" id="lanUrlBase" name="lan_url_base" class="form-control" value="<?= $lanEscape($lanBase) ?>" placeholder="https://pos.lan" <?= $lanActiva ? 'required' : 'disabled' ?> aria-describedby="lanUrlAyuda">
            <div class="form-text" id="lanUrlAyuda">Usa el nombre o IP del servidor que puedan abrir todas las cajas. Esta dirección se aplicará al sitio y a los QR de tickets.</div>
            <div class="mt-3 p-3 bg-light rounded">
                <span class="fw-semibold">Dirección para abrir desde la caja:</span>
                <a href="<?= $lanEscape($lanBase . '/pos/') ?>" target="_blank" rel="noopener" class="d-block text-break" data-lan-pos-url><?= $lanEscape($lanBase . '/pos/') ?></a>
            </div>
            <ul class="mt-3 mb-3">
                <li>Ventas, caja, reportes, inventario y cocina utilizan el servidor y su base de datos local.</li>
                <li>Gráficos, fuentes, sonidos y QR se sirven desde la LAN.</li>
                <li>Se conservan los avisos locales y se desactivan los envíos push externos, el clima y la IA remota.</li>
            </ul>
            <p class="small text-muted mb-3">El servidor debe tener HTTPS preparado. En cada caja, configura pos.lan hacia 172.17.0.3 e instala la CA local como confiable. Las cajas necesitan conexión con el servidor; no necesitan salida a internet.</p>
            <p class="small"><a href="<?= $lanEscape($lanBase . '/assets/certificados/palweb-pos-lan-ca.crt') ?>" target="_blank" rel="noopener">Descargar la CA del servidor para instalarla en las cajas</a></p>
            <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Guardar modo de trabajo</button>
            <span class="small text-muted ms-2" data-lan-pending aria-live="polite"></span>
        </div>
    </div>
</form>
<?php if ($lanActiva && isset($pdo) && $pdo instanceof PDO): ?>
    <?php
    require_once __DIR__ . '/pos_lan_cajas.php';
    $lanCajas = null;
    try {
        $lanCajas = pos_lan_listar_cajas($pdo, (int)($currentConfig['id_empresa'] ?? $config['id_empresa'] ?? 1));
    } catch (PDOException $e) {
        error_log('No se pudo consultar el registro de cajas LAN: ' . $e->getMessage());
    }
    ?>
    <section class="card mb-4">
        <h2 class="card-header fs-5">Cajas que abrieron el POS</h2>
        <div class="card-body">
            <p>El nombre se elige en cada caja. La IP es la dirección que vio el servidor. Recarga esta página para actualizar el registro.</p>
            <?php if ($lanCajas === null): ?>
                <p class="text-danger mb-0">No se pudo consultar el registro de cajas.</p>
            <?php elseif (!$lanCajas): ?>
                <p class="text-muted mb-0">Aún no hay cajas registradas.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th scope="col">Caja</th><th scope="col">IP</th><th scope="col">Última actividad</th><th scope="col">Estado</th></tr></thead>
                        <tbody>
                            <?php foreach ($lanCajas as $cajaLan): ?>
                                <tr>
                                    <td><?= $lanEscape($cajaLan['nombre'] ?: 'Sin nombre') ?> <small class="text-muted">(<?= $lanEscape(substr($cajaLan['dispositivo'], 0, 8)) ?>)</small></td>
                                    <td><?= $lanEscape($cajaLan['ip']) ?></td>
                                    <td><?= $lanEscape($cajaLan['ultimo_acceso']) ?></td>
                                    <td><?= $cajaLan['reciente'] ? 'Actividad reciente' : 'Sin actividad reciente' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<script src="assets/js/pos-lan-config.js?v=1" defer></script>
