<?php
function proveedores_listar(PDO $pdo, int $empresa): array {
    $stmt = $pdo->prepare('SELECT id, nombre FROM proveedores_productos WHERE id_empresa = ? ORDER BY nombre');
    $stmt->execute([$empresa]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function proveedores_validar(PDO $pdo, int $empresa, string $nombre): ?string {
    $nombre = trim($nombre);
    if ($nombre === '') return null;
    $stmt = $pdo->prepare('SELECT nombre FROM proveedores_productos WHERE id_empresa = ? AND nombre = ?');
    $stmt->execute([$empresa, $nombre]);
    $existente = $stmt->fetchColumn();
    if ($existente === false) throw new InvalidArgumentException('Seleccione un proveedor válido.');
    return (string)$existente;
}
