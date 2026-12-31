<?php
require_once __DIR__ . '/pos_pin_helpers.php';

function pos_cashier_ensure_pin_column(PDO $pdo): void
{
    $column = $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pos_cashiers' AND COLUMN_NAME = 'pin'");
    $length = (int)$column->fetchColumn();
    if ($length > 0 && $length < 255) $pdo->exec('ALTER TABLE pos_cashiers MODIFY pin VARCHAR(255) NOT NULL');
}
// Alta y edición de cajeros con la misma validación de PIN que utiliza el acceso POS.
function pos_cashier_save(PDO $pdo, array $cashier): void
{
    $pin = trim((string)($cashier['pin'] ?? ''));
    if (!preg_match('/\A[0-9]{4,10}\z/', $pin)) {
        throw new RuntimeException('El PIN del cajero debe contener entre 4 y 10 dígitos.');
    }

    pos_cashier_ensure_pin_column($pdo);
    // Serializar el alta: dos hashes con distinta sal no comparten uniq_pin.
    if ((int)$pdo->query("SELECT GET_LOCK('palweb_cashier_pin_save', 10)")->fetchColumn() !== 1) {
        throw new RuntimeException('Hay otro cajero guardándose. Inténtalo de nuevo.');
    }
    try {
        $cashierId = (int)($cashier['id'] ?? 0);
        $duplicateMessage = 'Ese PIN ya está asignado a otro cajero. Elige un PIN diferente. Los cajeros inactivos también reservan su PIN.';
        // uniq_pin es global. Incluir inactivos y excluir solamente el registro editado.
        $existing = $pdo->prepare('SELECT pin FROM pos_cashiers WHERE id <> ?');
        $existing->execute([$cashierId]);
        foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $storedPin) {
            $storedPin = (string)$storedPin;
            if (pos_pin_matches($pin, $storedPin)) {
                throw new RuntimeException($duplicateMessage);
            }
        }

        $values = [
            (string)$cashier['nombre'], password_hash($pin, PASSWORD_DEFAULT), (string)$cashier['rol'],
            (int)$cashier['id_empresa'], (int)$cashier['id_sucursal'],
            (int)$cashier['id_almacen'], (int)$cashier['activo'],
        ];
        try {
            if ($cashierId > 0) {
                $stmt = $pdo->prepare('UPDATE pos_cashiers SET nombre = ?, pin = ?, rol = ?, id_empresa = ?, id_sucursal = ?, id_almacen = ?, activo = ? WHERE id = ?');
                $values[] = $cashierId;
            } else {
                $stmt = $pdo->prepare('INSERT INTO pos_cashiers (nombre, pin, rol, id_empresa, id_sucursal, id_almacen, activo) VALUES (?, ?, ?, ?, ?, ?, ?)');
            }
            $stmt->execute($values);
        } catch (PDOException $e) {
            // Cubrir también dos altas simultáneas con el mismo PIN.
            if ((int)($e->errorInfo[1] ?? 0) === 1062 && stripos($e->getMessage(), 'uniq_pin') !== false) {
                throw new RuntimeException($duplicateMessage, 0, $e);
            }
            throw $e;
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('palweb_cashier_pin_save')");
    }
}
