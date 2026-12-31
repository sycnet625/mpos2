<?php
declare(strict_types=1);
session_start();
require_once __DIR__.'/pos_security.php';
header('Cache-Control: private, no-store');
if (($_SESSION['admin_logged_in']??false)!==true || (int)($_SESSION['user_id']??0)<=0) {http_response_code(403);exit;}
require_once __DIR__.'/db.php';
require_once __DIR__.'/config_loader.php';
require_once __DIR__.'/reservas_movil_cakes.php';
try {
    $jpeg=rm_imagen($pdo,(int)$config['id_empresa'],(int)$config['id_sucursal'],(string)($_GET['ref']??''));
    header('Content-Type: image/jpeg');
    header('X-Content-Type-Options: nosniff');
    echo $jpeg;
} catch (InvalidArgumentException $e) { http_response_code(404); }
