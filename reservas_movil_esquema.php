<?php
declare(strict_types=1);

function rm_instalar(PDO $pdo, bool $temporal=false): void
{
    $crear=$temporal ? 'CREATE TEMPORARY TABLE ' : 'CREATE TABLE IF NOT EXISTS ';
    foreach ([
        'reservas_movil_cakes' => 'id_empresa INT, id_sucursal INT, venta INT, opciones LONGTEXT NOT NULL,
            PRIMARY KEY(id_empresa,id_sucursal,venta)',
        'reservas_movil_imagenes' => 'id_empresa INT, id_sucursal INT, referencia CHAR(32), usuario INT NOT NULL,
            creado DATETIME NOT NULL, receta CHAR(64) NOT NULL, imagen MEDIUMBLOB,
            PRIMARY KEY(id_empresa,id_sucursal,referencia), INDEX cuota(id_empresa,id_sucursal,usuario,creado)',
        'reservas_movil_repartidores' => 'id INT PRIMARY KEY AUTO_INCREMENT, id_empresa INT NOT NULL, id_sucursal INT NOT NULL,
            nombre VARCHAR(80) NOT NULL, clave CHAR(64) NOT NULL UNIQUE, lat DOUBLE, lon DOUBLE, visto DATETIME,
            INDEX sucursal(id_empresa,id_sucursal)',
        'reservas_movil_destinos' => 'id_empresa INT, id_sucursal INT, venta INT, repartidor INT, lat DOUBLE, lon DOUBLE,
            direccion VARCHAR(255) NOT NULL, PRIMARY KEY(id_empresa,id_sucursal,venta), INDEX asignado(repartidor)'
    ] as $tabla=>$campos) {
        $pdo->exec($crear.$tabla.' ('.$campos.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
}
