<?php
// Datos ficticios: valida altas y edición sin conectarse a la base de datos real.
require_once dirname(__DIR__) . '/pos_cashier_helpers.php';

class CajerosPruebaPDO extends PDO
{
    public array $registros;
    public array $escrituras = [];
    public ?PDOException $errorGuardar = null;

    public function __construct(array $registros = [])
    {
        $this->registros = $registros;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new CajerosPruebaStatement($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return new CajerosPruebaStatement($this, $query);
    }
}

class CajerosPruebaStatement extends PDOStatement
{
    private array $parametros = [];

    public function __construct(private CajerosPruebaPDO $pdoPrueba, private string $consulta) {}

    public function execute(?array $params = null): bool
    {
        $this->parametros = $params ?? [];
        if (!str_starts_with($this->consulta, 'SELECT')) {
            if ($this->pdoPrueba->errorGuardar) throw $this->pdoPrueba->errorGuardar;
            $this->pdoPrueba->escrituras[] = [$this->consulta, $this->parametros];
        }
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return array_values(array_map(
            static fn(array $row): string => $row['pin'],
            array_filter($this->pdoPrueba->registros, fn(array $row): bool => $row['id'] !== $this->parametros[0])
        ));
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return str_contains($this->consulta, 'CHARACTER_MAXIMUM_LENGTH') ? 255 : 1;
    }
}

function comprobar(bool $ok, string $mensaje): void
{
    if (!$ok) throw new RuntimeException($mensaje);
}

function debeRechazar(CajerosPruebaPDO $pdo, array $datos, string $texto): void
{
    try {
        pos_cashier_save($pdo, $datos);
    } catch (RuntimeException $e) {
        comprobar(str_contains($e->getMessage(), $texto), 'Mensaje inesperado para el rechazo.');
        comprobar($pdo->escrituras === [], 'Un rechazo no debe modificar cajeros.');
        comprobar(!str_contains($e->getMessage(), 'SQLSTATE'), 'No debe mostrarse el error SQL de duplicado.');
        return;
    }
    throw new RuntimeException('Se esperaba rechazar la operación.');
}

$datos = ['id' => 0, 'nombre' => 'Cajero de prueba', 'pin' => '1357', 'rol' => 'cajero', 'id_empresa' => 1, 'id_sucursal' => 2, 'id_almacen' => 3, 'activo' => 1];
$hashPrueba = password_hash('1357', PASSWORD_DEFAULT);

$libre = new CajerosPruebaPDO();
pos_cashier_save($libre, $datos);
comprobar(count($libre->escrituras) === 1, 'Un PIN libre debe permitir el alta.');
comprobar(str_starts_with($libre->escrituras[0][0], 'INSERT'), 'El alta debe crear un cajero.');
comprobar($libre->escrituras[0][1][1] !== '1357' && password_verify('1357', $libre->escrituras[0][1][1]), 'El PIN debe guardarse protegido desde el alta.');

debeRechazar(new CajerosPruebaPDO([['id' => 9, 'pin' => '1357']]), $datos, 'ya está asignado');
debeRechazar(new CajerosPruebaPDO([['id' => 9, 'pin' => $hashPrueba]]), $datos, 'ya está asignado');
debeRechazar(new CajerosPruebaPDO([['id' => 9, 'pin' => '1357', 'activo' => 0]]), $datos, 'ya está asignado');

foreach (['1357', $hashPrueba] as $pinPropio) {
    $editar = new CajerosPruebaPDO([['id' => 9, 'pin' => $pinPropio]]);
    pos_cashier_save($editar, array_replace($datos, ['id' => 9]));
    comprobar(count($editar->escrituras) === 1 && str_starts_with($editar->escrituras[0][0], 'UPDATE'), 'El mismo cajero puede conservar su PIN.');
}
debeRechazar(new CajerosPruebaPDO([['id' => 8, 'pin' => $hashPrueba]]), array_replace($datos, ['id' => 9]), 'ya está asignado');
foreach (['123', '12345678901', '12a4'] as $invalido) {
    debeRechazar(new CajerosPruebaPDO(), array_replace($datos, ['pin' => $invalido]), 'entre 4 y 10 dígitos');
}

$ceros = new CajerosPruebaPDO();
pos_cashier_save($ceros, array_replace($datos, ['pin' => '0031']));
comprobar(password_verify('0031', $ceros->escrituras[0][1][1]), 'Deben conservarse los ceros iniciales.');

$concurrente = new CajerosPruebaPDO();
$concurrente->errorGuardar = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key 'uniq_pin'");
$concurrente->errorGuardar->errorInfo = ['23000', 1062, 'uniq_pin'];
debeRechazar($concurrente, $datos, 'ya está asignado');

$otroError = new CajerosPruebaPDO();
$otroError->errorGuardar = new PDOException('Error de conexión de prueba');
try {
    pos_cashier_save($otroError, $datos);
    throw new RuntimeException('No debe ocultarse un error ajeno al PIN duplicado.');
} catch (PDOException $e) {
    comprobar($e === $otroError->errorGuardar, 'Debe conservarse el error ajeno al PIN.');
}
echo "13 comprobaciones correctas: PIN libre, duplicado legacy/protegido/inactivo, edición, formato, ceros iniciales y altas simultáneas.\n";
