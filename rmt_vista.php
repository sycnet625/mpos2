<?php
require_once __DIR__ . '/red_local.php';
// Vista compartida con las pruebas de interfaz; el acceso se comprueba en la página principal.
if (!isset($terminales,$rows,$terminal,$aviso)) { http_response_code(404); exit; }
$desde = $desde ?? date('Y-m-d',strtotime('-6 days'));
$hasta = $hasta ?? date('Y-m-d');
$h = static fn($value): string => htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$estados = ['actual'=>'Ubicación reciente','ultima_conocida'=>'Última ubicación conocida','sin_permiso'=>'Sin permiso de ubicación','ubicacion_desactivada'=>'Ubicación desactivada','sin_ubicacion'=>'Sin ubicación disponible'];
$diagnostico = $terminalActual ? json_decode($terminalActual['diagnostico'] ?? 'null',true) : null;
$puntos = [];
foreach (array_reverse($rows) as $row) {
    if ($row['latitud'] === null || $row['longitud'] === null) continue;
    $puntos[] = ['id'=>(string)$row['id'],'lat'=>(float)$row['latitud'],'lon'=>(float)$row['longitud'],'precision'=>$row['precision_m']!==null?(float)$row['precision_m']:null,'fecha'=>$row['fecha'],'hora'=>$row['hora'],'fechaUbicacion'=>$row['ubicacion_fecha'],'estado'=>$estados[$row['ubicacion_estado']] ?? $row['ubicacion_estado'],'diagnostico'=>json_decode($row['diagnostico']??'null',true)];
}
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ubicaciones de terminales Android</title>
<link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css">
<style>
*{box-sizing:border-box}body{font:15px system-ui,sans-serif;margin:0;background:#f4f7fb;color:#193149}main{max-width:1440px;margin:auto;padding:24px}a{color:#086d99}h1{font-size:27px;margin-bottom:8px}p{line-height:1.5}.muted,small{color:#536a7d}small{display:block;margin-top:5px}.card{background:#fff;border:1px solid #dce3ea;border-radius:14px;padding:18px;margin:18px 0}.filters,.map-tools{display:flex;align-items:end;gap:12px;flex-wrap:wrap}label{display:block;font-weight:600;margin-bottom:6px}select,button,input[type=date]{font:inherit;border:1px solid #bccbd8;border-radius:8px;padding:10px 12px;background:#fff;color:#193149}select{max-width:100%}button{cursor:pointer}button.primary{background:#086d99;color:#fff;border-color:#086d99}button:disabled{cursor:default;opacity:.5}.grow{flex:1;min-width:200px}.grow select{width:100%}#map{height:450px;border-radius:10px;margin-top:16px;background:#e6edf3;z-index:0}#map-status{min-height:24px;margin:12px 0 0}#selected-info{border-left:4px solid #08998b;padding:12px 14px;margin:14px 0;background:#edfdfa;line-height:1.6}.check{display:flex;align-items:center;gap:8px;padding:10px 0;margin:0;font-weight:400}.table{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:12px;border-bottom:1px solid #dce3ea;vertical-align:top}th{background:#eaf0f5;white-space:nowrap}tr.selected td{background:#dcfaf4}tr.selected td:first-child{box-shadow:inset 4px 0 #08998b}.diagnostics-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px}.diagnostics-grid strong{display:block;font-size:20px;margin-top:5px}.notice{padding:12px;background:#fff1d6;border-radius:8px}.leaflet-popup-content{line-height:1.6}@media(max-width:600px){main{padding:14px}.card{padding:12px}h1{font-size:23px}#map{height:340px}.filters>*{width:100%}.map-tools button{flex:1}.check{width:100%}}
</style></head><body><main>
<a href="reservas.php">‹ Volver a reservas</a><h1>Ubicaciones de terminales Android</h1>
<p class="muted">Se conservan 30 días de historial, hasta 10 000 muestras por terminal de esta sucursal. Selecciona un terminal y una ubicación para verla en el mapa.</p>
<?php if ($aviso !== ''): ?><p class="notice"><?= $h($aviso) ?></p><?php endif; ?>
<form class="card filters" method="get"><div class="grow"><label for="terminal">Terminal</label><select id="terminal" name="terminal" <?= !$terminales?'disabled':'' ?>>
<?php if (!$terminales): ?><option>No hay terminales registrados</option><?php endif; ?>
<?php foreach ($terminales as $item): ?><option value="<?= $h($item['terminal_id']) ?>" <?= $terminal===$item['terminal_id']?'selected':'' ?>><?= $h($item['nombre']) ?> · <?= $h(substr($item['terminal_id'],-8)) ?> · <?= (int)$item['registros'] ?> registros</option><?php endforeach; ?>
</select></div><div><label for="desde">Desde</label><input type="date" id="desde" name="desde" value="<?= $h($desde) ?>" required></div><div><label for="hasta">Hasta</label><input type="date" id="hasta" name="hasta" value="<?= $h($hasta) ?>" required></div><button class="primary" <?= !$terminales?'disabled':'' ?>>Ver historial</button><a href="rmt.php">Actualizar</a></form>
<?php if (count($rows)>=3000): ?><p class="notice">Se muestran las 3000 muestras más recientes del intervalo. Reduce las fechas para consultar el resto.</p><?php endif; ?>
<?php if ($terminalActual): ?><p><strong><?= $h($terminalActual['nombre']) ?></strong> · <?= $h($terminalActual['modelo']) ?><small>Última conexión: <?= $h($terminalActual['fecha']) ?> · <?= count($rows) ?> registros · <?= count($puntos) ?> con coordenadas</small></p><?php endif; ?>
<?php if ($terminalActual): ?><section class="card" id="terminal-diagnostics"><h2>Diagnóstico del terminal</h2>
<?php if (is_array($diagnostico)): ?><div class="diagnostics-grid">
<div>Batería<strong><?= isset($diagnostico['bateria']) ? $h($diagnostico['bateria']).'%' : 'Sin dato' ?></strong><small><?= !empty($diagnostico['cargando'])?'Cargando':'Sin cargar' ?></small></div>
<div>Red<strong><?= $h($diagnostico['red'] ?? 'Sin dato') ?></strong><small><?= !empty($diagnostico['internet'])?'Internet disponible':'Sin internet validado' ?></small></div>
<div>Cambios pendientes<strong><?= $h($diagnostico['pendientes'] ?? 0) ?></strong><small><?= $h($diagnostico['conflictos'] ?? 0) ?> conflictos · <?= $h($diagnostico['errores'] ?? 0) ?> con error</small></div>
<div>Ubicación<strong><?= $h($diagnostico['permiso_ubicacion'] ?? 'Sin dato') ?></strong><small>GPS <?= !empty($diagnostico['gps_activo'])?'activado':'desactivado' ?> · Segundo plano <?= !empty($diagnostico['ubicacion_fondo'])?'permitido':'no permitido' ?></small></div>
<div>Última comunicación<strong style="font-size:16px"><?= $h($diagnostico['ultimo_contacto'] ?? 'Sin dato') ?></strong></div>
<div>Última sincronización<strong style="font-size:16px"><?= $h($diagnostico['ultima_sincronizacion'] ?? 'Sin dato') ?></strong></div>
</div><?php if (!empty($diagnostico['error_sync'])): ?><p class="notice"><?= $h($diagnostico['error_sync']) ?></p><?php endif; ?>
<small>Diagnóstico recibido en el último registro: <?= $h($terminalActual['fecha']) ?>.</small>
<?php else: ?><p class="muted">Este terminal todavía no ha enviado un diagnóstico. Estará disponible después de actualizar la APK y recibir un nuevo registro.</p><?php endif; ?></section><?php endif; ?>
<section class="card" aria-label="Mapa e historial de ubicaciones"><div class="map-tools"><div class="grow"><label for="location">Ubicación elegida</label><select id="location" <?= !$puntos?'disabled':'' ?>>
<?php if (!$puntos): ?><option>No hay ubicaciones con coordenadas</option><?php endif; ?>
<?php foreach (array_reverse($puntos) as $punto): ?><option value="<?= $h($punto['id']) ?>"><?= $h($punto['hora']) ?> · <?= $h($punto['estado']) ?></option><?php endforeach; ?>
</select></div><button type="button" id="show-all" <?= !$puntos?'disabled':'' ?>>Ver todo el recorrido</button><label class="check"><input type="checkbox" id="show-route" checked <?= !$puntos?'disabled':'' ?>> Trazar recorrido</label></div>
<div id="map"></div><p id="map-status" role="status" aria-live="polite"></p><div id="selected-info" hidden></div>
<small>La línea une las posiciones registradas en orden de captura; no representa un seguimiento continuo. Las posiciones antiguas conservan la fecha original de captura. Mapa base de OpenStreetMap.</small></section>
<section class="card"><h2>Historial de ubicaciones</h2><div class="table"><table><thead><tr><th>Hora del registro</th><th>Estado y coordenadas</th><th>Fecha de ubicación</th><th>Precisión</th><th>Mapa</th></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr data-location-id="<?= $h($row['id']) ?>"><td><?= $h($row['hora']) ?><small>Recibido: <?= $h($row['fecha']) ?></small></td><td><?= $h($estados[$row['ubicacion_estado']] ?? $row['ubicacion_estado']) ?><?php if ($row['latitud']!==null && $row['longitud']!==null): ?><small><?= $h($row['latitud']) ?>, <?= $h($row['longitud']) ?></small><?php endif; ?></td><td><?= $h($row['ubicacion_fecha'] ?? '—') ?></td><td><?= $row['precision_m']!==null?$h($row['precision_m']).' m':'—' ?></td><td><?php if ($row['latitud']!==null && $row['longitud']!==null): ?><button type="button" data-show-location="<?= $h($row['id']) ?>">Ver en mapa</button><?php else: ?><span class="muted">Sin coordenadas</span><?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="5">Todavía no hay registros para este terminal. Se reciben durante la sincronización de la APK cuando hay conexión y los permisos correspondientes.</td></tr><?php endif; ?>
</tbody></table></div></section>
<script id="terminal-map-data" type="application/json"><?= json_encode(['puntos'=>$puntos,'elegida'=>$ubicacionElegida,'solo_lan'=>palweb_solo_lan()],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) ?></script>
<script src="assets/vendor/leaflet/leaflet.js"></script><script src="assets/js/reservas-terminales-mapa.js"></script>
</main><?php include_once __DIR__ . '/lan_footer.php'; ?>
</body></html>
