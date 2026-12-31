<?php
require_once __DIR__ . '/pos_security.php';
pos_security_bootstrap_session();
if (($_SESSION['admin_logged_in']??false)!==true) { header('Location: login.php?redirect=%2Fpos_ai.php'); exit; }
pos_security_enforce_session(false);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_loader.php';
$token=pos_security_ensure_csrf_token();
$today=date('Y-m-d');
$yesterday=date('Y-m-d',strtotime('-1 day'));
$empresa=(int)$config['id_empresa']; $sucursal=(int)$config['id_sucursal']; $almacen=(int)$config['id_almacen'];
session_write_close();
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="<?=htmlspecialchars($token,ENT_QUOTES,'UTF-8')?>">
<title>Asistente IA · PalWeb</title>
<link rel="stylesheet" href="assets/css/bootstrap.min.css"><link rel="stylesheet" href="assets/css/all.min.css">
<link rel="stylesheet" href="assets/css/pos-ai.css?v=2"><script src="assets/js/pos-ai.js?v=3" defer></script></head>
<body><main class="ai-shell">
<header class="ai-hero"><div><span class="ai-eyebrow">PALWEB · ADMINISTRACIÓN</span><h1><i class="fas fa-robot" aria-hidden="true"></i> Asistente IA</h1>
<p>Entiende tus ventas, revisa ganancias y consulta el inventario.</p><small>Empresa <?=$empresa?> · Sucursal <?=$sucursal?> · Almacén <?=$almacen?> · Solo consultas</small></div>
<a class="btn btn-light" href="dashboard.php">Volver al panel</a></header>
<div id="aiFeedback" class="alert" role="alert" hidden></div>
<section class="ai-card ai-automation" aria-label="Seguimiento automático">
<div class="ai-automation-heading"><div><h2>Seguimiento automático</h2><p id="aiAutoStatus" role="status">Cargando alertas y resumen diario…</p></div>
<button type="button" id="aiRefresh" class="btn btn-outline-primary">Actualizar revisión</button></div>
<div class="ai-automation-grid"><div><h3>Alertas para revisar <span id="aiAlertCount" class="badge bg-danger">0</span></h3><div id="aiAlerts"></div></div>
<div><h3>Último resumen diario</h3><div id="aiDailySummary"><p>El resumen aparecerá después de la primera revisión.</p></div></div></div>
<small>Revisión cada cinco minutos. Avisos dentro del panel, sin consumir IA. No cambia datos del negocio.</small></section>
<div class="ai-layout"><section class="ai-main" aria-label="Conversación con el asistente">
<div class="ai-toolbar"><div><label for="aiStart">Desde</label><input id="aiStart" type="date" class="form-control" value="<?=$yesterday?>" required></div>
<div><label for="aiEnd">Hasta</label><input id="aiEnd" type="date" class="form-control" value="<?=$yesterday?>" required></div>
<button type="button" id="aiToday" class="btn btn-outline-secondary" data-date="<?=$today?>">Hoy</button>
<button type="button" id="aiYesterday" class="btn btn-outline-secondary" data-date="<?=$yesterday?>">Ayer</button></div>
<div class="ai-suggestions"><button type="button" data-prompt="resumen">Resumen del período</button><button type="button" data-prompt="comparar">Comparar con período anterior</button>
<button type="button" data-prompt="costos">Revisar precios y costos</button><button type="button" data-prompt="gastos">Comprobar gastos de casa</button>
<button type="button" data-report="resumen_diario">Resumen diario</button><button type="button" data-report="recomendar_compras">Compras sugeridas</button>
<button type="button" data-report="auditar_caja">Auditar caja</button><button type="button" data-report="comparar_sucursales">Comparar sucursales</button>
<a href="#aiSimulationForm" class="btn btn-sm btn-outline-primary">Simular un precio</a></div>
<div id="aiMessages" class="ai-messages" role="log" aria-live="polite" aria-relevant="additions">
<article class="ai-message ai-assistant"><strong>Tu asistente de negocio</strong><p>Puedes preguntar «¿qué productos aportaron más ganancia?» o «¿hubo ventas por debajo del costo?». Selecciona un período de hasta 31 días.</p>
<p>Las respuestas incluyen los datos consultados. La ganancia es bruta y excluye los productos llevados a gastos de casa.</p></article></div>
<form id="aiChatForm" class="ai-composer"><label for="aiQuestion">Tu pregunta</label><textarea id="aiQuestion" class="form-control" rows="3" maxlength="2000" placeholder="¿Por qué la ganancia fue parecida a la del día anterior?" required></textarea>
<p id="aiAvailability" role="status">Cargando el estado de la IA…</p>
<div class="ai-compose-actions"><span id="aiBusy" role="status" hidden>Consultando tus datos…</span><button type="button" id="aiClear" class="btn btn-outline-secondary">Nueva conversación</button><button id="aiOpenSettings" class="btn btn-outline-primary" type="button" hidden>Configurar IA</button><button id="aiSend" class="btn btn-primary" type="submit" disabled>Consultar IA</button></div></form>
<p class="ai-footnote">Comprueba los tickets antes de tomar decisiones. El asistente no cambia precios, costos, ventas ni existencias.</p></section>
<aside class="ai-sidebar">
<section class="ai-card"><h2>Informes directos</h2><p>Consulta cifras verificables sin consumir IA, incluso si todavía no has configurado la clave.</p>
<div class="ai-reports"><button class="btn btn-outline-primary" data-report="resumen_periodo">Ventas y ganancias</button><button class="btn btn-outline-primary" data-report="gastos_casa">Productos llevados a gastos</button>
<button class="btn btn-outline-primary" data-report="revisar_productos">Alertas de precios y costos</button><button class="btn btn-outline-primary" data-report="inventario_actual">Inventario y mínimos</button>
<button class="btn btn-outline-primary" data-report="resumen_diario">Resumen diario · fecha Hasta</button><button class="btn btn-outline-primary" data-report="auditar_caja">Auditoría de caja</button>
<button class="btn btn-outline-primary" data-report="comparar_sucursales">Comparar sucursales de la empresa</button></div></section>
<section class="ai-card"><h2>Compras sugeridas</h2><p>Estima reposición con ventas hasta la fecha «Hasta» y existencias actuales.</p>
<label for="aiHistoryDays">Historial de ventas</label><select id="aiHistoryDays" class="form-select"><option value="7">7 días</option><option value="14" selected>14 días</option><option value="30">30 días</option></select>
<button type="button" class="btn btn-outline-primary mt-3" data-report="recomendar_compras">Calcular compras sugeridas</button></section>
<section class="ai-card"><h2>Simular precio</h2><p>Compara ganancias a igual cantidad, sin cambiar el precio de venta.</p><form id="aiSimulationForm">
<label for="aiSimCode">Código del producto</label><input id="aiSimCode" class="form-control" maxlength="50" required>
<label for="aiSimPrice">Precio propuesto (CUP)</label><input id="aiSimPrice" class="form-control" type="number" min="0" max="100000000" step="0.01" required>
<label for="aiSimQty">Cantidad a vender</label><input id="aiSimQty" class="form-control" type="number" min="0.0001" max="1000000" step="0.0001" value="1" required>
<button class="btn btn-outline-primary mt-3" type="submit">Simular ganancia</button></form></section>
<section class="ai-card"><details><summary>Configurar seguimiento</summary><form id="aiOperationsForm">
<label class="ai-check"><input id="aiAutoAlerts" type="checkbox" checked> Alertas automáticas</label>
<label class="ai-check"><input id="aiAutoDaily" type="checkbox" checked> Resumen diario automático</label>
<label for="aiLeadDays">Plazo de entrega de compras (días)</label><input id="aiLeadDays" class="form-control" type="number" min="0" max="60" value="3" required>
<label for="aiCoverDays">Cobertura después de la entrega (días)</label><input id="aiCoverDays" class="form-control" type="number" min="1" max="90" value="7" required>
<label for="aiDropPct">Alertar si la ganancia diaria baja (%)</label><input id="aiDropPct" class="form-control" type="number" min="1" max="100" value="30" required>
<p class="ai-footnote">La caída se compara con el día anterior una vez cerrado. Los precios distintos al catálogo requieren comprobación; pueden ser ventas legítimas.</p>
<button class="btn btn-primary" type="submit">Guardar seguimiento</button></form></details></section>
<section class="ai-card"><h2>Estado y consumo</h2><p id="aiStatus" role="status">Cargando configuración…</p><progress id="aiQuota" value="0" max="200000" aria-label="Consumo mensual de tokens"></progress><small id="aiUsage"></small></section>
<section class="ai-card"><details id="aiSettings"><summary>Configuración de IA</summary>
<form id="aiSettingsForm"><label class="ai-check"><input id="aiEnabled" type="checkbox"> Activar asistente</label>
<label for="aiKey">Clave de OpenAI API</label><input id="aiKey" class="form-control" type="password" autocomplete="new-password" maxlength="504" placeholder="sk-…">
<small>Se cifra en el servidor. Déjala vacía para conservarla. Nunca se devuelve al navegador.</small>
<label class="ai-check"><input id="aiDeleteKey" type="checkbox"> Eliminar clave guardada</label>
<label for="aiModel">Modelo</label><input id="aiModel" class="form-control" value="gpt-6.1-terra" maxlength="95" required>
<label for="aiLimit">Límite mensual de tokens por empresa</label><input id="aiLimit" class="form-control" type="number" min="10000" max="10000000" step="1000" value="200000" required>
<p class="ai-footnote">El consumo de API se factura aparte de ChatGPT. Este límite es de tokens, no de dinero. Las llamadas sin respuesta conservan una reserva preventiva de consumo.</p>
<p class="ai-footnote">Al consultar IA, se envían tu pregunta y los datos comerciales necesarios a OpenAI. Las consultas automáticas omiten los datos personales de los clientes.</p>
<button class="btn btn-primary" type="submit">Guardar configuración</button><a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer" class="d-block mt-2">Obtener clave de API</a></form></details></section>
</aside></div></main>
<?php require __DIR__ . '/menu_master.php'; ?>
</body></html>
