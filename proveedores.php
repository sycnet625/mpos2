<?php
require_once __DIR__ . '/admin_security.php';
require_once __DIR__ . '/config_loader.php';
require_once __DIR__ . '/proveedores_helper.php';
$empresa = (int)($config['id_empresa'] ?? 1);
if (isset($_GET['listar'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(proveedores_listar($pdo, $empresa), JSON_UNESCAPED_UNICODE);
    exit;
}
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $accion = (string)($_POST['accion'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        $nombre = trim((string)($_POST['nombre'] ?? ''));
        if (in_array($accion, ['crear', 'editar'], true) && ($nombre === '' || mb_strlen($nombre, 'UTF-8') > 200)) {
            throw new RuntimeException('Indique un nombre de hasta 200 caracteres.');
        }
        $pdo->beginTransaction();
        if ($accion === 'crear') {
            $stmt = $pdo->prepare('INSERT INTO proveedores_productos (id_empresa, nombre) VALUES (?, ?)');
            $stmt->execute([$empresa, $nombre]);
        } elseif ($accion === 'editar' || $accion === 'eliminar') {
            $stmt = $pdo->prepare('SELECT nombre FROM proveedores_productos WHERE id = ? AND id_empresa = ? FOR UPDATE');
            $stmt->execute([$id, $empresa]);
            $anterior = $stmt->fetchColumn();
            if ($anterior === false) throw new RuntimeException('Proveedor no encontrado.');
            if ($accion === 'editar') {
                $stmt = $pdo->prepare('UPDATE proveedores_productos SET nombre = ? WHERE id = ? AND id_empresa = ?');
                $stmt->execute([$nombre, $id, $empresa]);
                $stmt = $pdo->prepare('UPDATE productos SET proveedor = ? WHERE id_empresa = ? AND proveedor = ?');
                $stmt->execute([$nombre, $empresa, $anterior]);
            } else {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM productos WHERE id_empresa = ? AND proveedor = ?');
                $stmt->execute([$empresa, $anterior]);
                if ((int)$stmt->fetchColumn() > 0) throw new RuntimeException('No se puede eliminar un proveedor asignado a productos.');
                $stmt = $pdo->prepare('DELETE FROM proveedores_productos WHERE id = ? AND id_empresa = ?');
                $stmt->execute([$id, $empresa]);
            }
        } else throw new RuntimeException('Acción inválida.');
        $pdo->commit();
        header('Location: proveedores.php?guardado=1');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof PDOException && $e->getCode() === '23000' ? 'Ya existe un proveedor con ese nombre.' : ($e instanceof PDOException ? 'No se pudo guardar el proveedor.' : $e->getMessage());
        if ($e instanceof PDOException) error_log('proveedores: ' . $e->getMessage());
    }
}
$proveedores = proveedores_listar($pdo, $empresa);
function proveedor_html($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Proveedores</title><link rel="stylesheet" href="assets/css/bootstrap.min.css"><link rel="stylesheet" href="assets/css/all.min.css"><script src="assets/js/bootstrap.bundle.min.js" defer></script></head>
<body class="bg-light"><main class="container py-4" style="max-width: 900px">
<h1 class="h3 mb-2">Proveedores</h1><p class="text-secondary">Administre los proveedores disponibles para los productos.</p>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= proveedor_html($error) ?></div><?php elseif (isset($_GET['guardado'])): ?><div class="alert alert-success">Cambios guardados.</div><?php endif; ?>
<form method="post" class="card card-body mb-4"><div class="row g-2 align-items-end"><?= admin_security_form_token() ?><input type="hidden" name="accion" value="crear"><div class="col-sm"><label for="nuevo_proveedor" class="form-label">Nuevo proveedor</label><input class="form-control" id="nuevo_proveedor" name="nombre" maxlength="200" required></div><div class="col-sm-auto"><button class="btn btn-primary w-100">Agregar</button></div></div></form>
<div class="card card-body"><h2 class="h5">Listado</h2>
<?php if (!$proveedores): ?><p class="text-secondary mb-0">Todavía no hay proveedores.</p><?php endif; ?>
<?php foreach ($proveedores as $proveedor): ?><div class="border-top py-3"><form method="post" class="row g-2 align-items-center"><?= admin_security_form_token() ?><input type="hidden" name="id" value="<?= (int)$proveedor['id'] ?>"><div class="col-sm"><label class="visually-hidden" for="proveedor_<?= (int)$proveedor['id'] ?>">Nombre del proveedor</label><input class="form-control" id="proveedor_<?= (int)$proveedor['id'] ?>" name="nombre" value="<?= proveedor_html($proveedor['nombre']) ?>" maxlength="200" required></div><div class="col-auto"><button class="btn btn-outline-primary" name="accion" value="editar">Guardar</button></div><div class="col-auto"><button class="btn btn-outline-danger" name="accion" value="eliminar" formnovalidate onclick="return confirm('¿Eliminar este proveedor?')">Eliminar</button></div></form></div><?php endforeach; ?>
</div></main><?php include __DIR__ . '/menu_master.php'; ?></body></html>
