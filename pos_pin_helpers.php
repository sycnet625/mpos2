<?php
// Compatibilidad de credenciales durante la migración; nunca devolverlas a la interfaz.
function pos_pin_is_hash(string $stored): bool
{
    return password_get_info($stored)['algo'] !== null;
}

function pos_pin_matches(string $pin, string $stored): bool
{
    return pos_pin_is_hash($stored) ? password_verify($pin, $stored) : hash_equals($stored, $pin);
}

function pos_pin_protect_config(array $config): array
{
    foreach (($config['cajeros'] ?? []) as $index => $cashier) {
        $stored = (string)($cashier['pin'] ?? '');
        if ($stored !== '' && !pos_pin_is_hash($stored)) {
            $config['cajeros'][$index]['pin'] = password_hash($stored, PASSWORD_DEFAULT);
        }
    }
    return $config;
}

function pos_pin_build_config_cashiers(array $existing, array $names, array $pins, array $refs, array $roles): array
{
    $result = [];
    foreach ($names as $index => $name) {
        $name = trim((string)$name);
        if ($name === '') continue;
        $pin = trim((string)($pins[$index] ?? ''));
        $ref = (string)($refs[$index] ?? '');
        if ($pin === '') {
            if ($ref === '' || !ctype_digit($ref) || !isset($existing[(int)$ref]['pin'])) {
                throw new RuntimeException('Debe indicar un PIN para cada cajero nuevo.');
            }
            $stored = (string)$existing[(int)$ref]['pin'];
        } else {
            if (!preg_match('/\A[0-9]{4,10}\z/', $pin)) {
                throw new RuntimeException('El PIN debe contener entre 4 y 10 dígitos.');
            }
            foreach ($result as $previous) {
                if (pos_pin_matches($pin, (string)$previous['pin'])) {
                    throw new RuntimeException('No se puede asignar el mismo PIN a dos cajeros.');
                }
            }
            // Comprobar también las filas conservadas que todavía no se procesaron.
            foreach ($names as $otherIndex => $otherName) {
                if ($otherIndex === $index || trim((string)$otherName) === '' || trim((string)($pins[$otherIndex] ?? '')) !== '') continue;
                $otherRef = (string)($refs[$otherIndex] ?? '');
                if (ctype_digit($otherRef) && isset($existing[(int)$otherRef]['pin']) && pos_pin_matches($pin, (string)$existing[(int)$otherRef]['pin'])) {
                    throw new RuntimeException('No se puede asignar el mismo PIN a dos cajeros.');
                }
            }
            $stored = password_hash($pin, PASSWORD_DEFAULT);
        }
        if ($stored !== '' && !pos_pin_is_hash($stored)) $stored = password_hash($stored, PASSWORD_DEFAULT);
        $role = (string)($roles[$index] ?? 'cajero');
        $result[] = ['nombre' => $name, 'pin' => $stored, 'rol' => in_array($role, ['cajero', 'supervisor', 'admin'], true) ? $role : 'cajero'];
    }
    if (!$result) throw new RuntimeException('Debe conservar al menos un cajero con PIN configurado.');
    return $result;
}
