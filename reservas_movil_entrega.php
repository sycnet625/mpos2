<?php
declare(strict_types=1);

// Entrega de reservas habituales: estado y salida de inventario en una sola transacción.
function reservas_movil_entregar(PDO $pdo, int $id, int $empresa, int $sucursal, int $almacenPredeterminado, string $estadoActual, string $usuario): void
{
    require_once __DIR__ . '/kardex_engine.php';
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        $query = $pdo->prepare("SELECT id_almacen, canal_origen, COALESCE(estado_reserva,'PENDIENTE') AS estado FROM ventas_cabecera WHERE id=? AND id_empresa=? AND id_sucursal=? AND tipo_servicio='reserva' FOR UPDATE");
        $query->execute([$id,$empresa,$sucursal]);
        $reserva = $query->fetch(PDO::FETCH_ASSOC);
        if (!$reserva || $reserva['canal_origen'] === 'Web Cakes') throw new RuntimeException('Reserva no disponible.');
        if ($reserva['estado'] === 'ENTREGADO') { if ($ownTransaction) $pdo->commit(); return; }
        if ($reserva['estado'] === 'CANCELADO') throw new RuntimeException('Una reserva cancelada no se puede entregar.');
        if ($reserva['estado'] !== $estadoActual) throw new RuntimeException('El estado cambió. Actualice la reserva.');
        $almacen = (int)$reserva['id_almacen'] ?: $almacenPredeterminado;
        $items = $pdo->prepare('SELECT id_producto, cantidad FROM ventas_detalle WHERE id_venta_cabecera=?');
        $items->execute([$id]);
        $product = $pdo->prepare('SELECT es_servicio FROM productos WHERE codigo=? AND id_empresa=? AND activo=1');
        $kardex = new KardexEngine($pdo);
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
            if ($item['id_producto']==='CAKE-A-MEDIDA') continue;
            $product->execute([$item['id_producto'],$empresa]);
            $data = $product->fetch(PDO::FETCH_ASSOC);
            if (!$data) throw new RuntimeException('Producto no disponible para esta empresa: '.$item['id_producto']);
            if ((int)$data['es_servicio'] === 1) continue;
            $kardex->registrarVenta($item['id_producto'],(float)$item['cantidad'],'ENTREGA-RESERVA-'.$id,$usuario,date('Y-m-d H:i:s'),$almacen,$sucursal,$empresa);
        }
        $update = $pdo->prepare("UPDATE ventas_cabecera SET estado_reserva='ENTREGADO', sincronizado=0 WHERE id=? AND id_empresa=? AND id_sucursal=? AND tipo_servicio='reserva'");
        $update->execute([$id,$empresa,$sucursal]);
        if ($ownTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
