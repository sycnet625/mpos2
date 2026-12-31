<?php
declare(strict_types=1);
require_once __DIR__ . '/dulces_catalogo_data.php';

function pdf_escape(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$executable = null;
foreach (['/usr/local/bin/wkhtmltopdf', '/usr/bin/wkhtmltopdf'] as $candidate) {
    if (is_executable($candidate)) { $executable = $candidate; break; }
}
if ($executable === null || !function_exists('proc_open')) {
    http_response_code(503);
    exit('No se puede generar el PDF en este momento.');
}
$productos = dulces_catalogo();
$categorias = array_unique(array_column($productos, 'category'));
ob_start();
?><!doctype html><html lang="es"><head><meta charset="utf-8"><style>
body{font-family:DejaVu Sans,sans-serif;color:#40243c;font-size:10pt}h1,h2{font-family:DejaVu Serif,serif}h1{font-size:25pt;margin:0 0 5px;color:#40243c}h2{font-size:16pt;color:#b42c63;margin:20px 0 10px}.intro{color:#725f70;margin:0 0 18px}.producto{border:1px solid #ead8da;border-radius:8px;padding:9px;margin-bottom:8px;page-break-inside:avoid}.foto{width:95px;height:76px;text-align:center;vertical-align:middle}.foto img{max-width:90px;max-height:72px}.contenido{padding-left:12px;vertical-align:middle}.nombre{font-size:11pt;font-weight:bold}.descripcion{color:#725f70;margin-top:4px;font-size:9pt}.precio{color:#d32d71;font-weight:bold;white-space:nowrap;text-align:right;vertical-align:middle;font-size:11pt}.producto table{width:100%;border-collapse:collapse}.pie{margin-top:20px;color:#725f70;font-size:8pt}
</style></head><body><h1>Catálogo de dulces</h1><p class="intro">Nuestros dulces y precios en CUP.</p>
<?php foreach ($categorias as $categoria): ?><h2><?= pdf_escape($categoria) ?></h2>
<?php foreach ($productos as $producto): if ($producto['category'] !== $categoria) continue;
    $imagen = '';
    $ruta = realpath(__DIR__ . '/' . $producto['image']);
    $base = realpath(__DIR__ . '/assets/dulces_catalogo');
    if ($ruta !== false && $base !== false && str_starts_with($ruta, $base . DIRECTORY_SEPARATOR) && is_file($ruta)) {
        $mime = mime_content_type($ruta);
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $imagen = 'data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($ruta));
        }
    }
?><div class="producto"><table><tr><td class="foto"><?php if ($imagen !== ''): ?><img src="<?= pdf_escape($imagen) ?>" alt=""><?php endif; ?></td><td class="contenido"><div class="nombre"><?= pdf_escape($producto['name']) ?></div><div class="descripcion"><?= pdf_escape($producto['description']) ?></div></td><td class="precio"><?= number_format((float)$producto['price'], 0, '.', ',') ?> CUP</td></tr></table></div><?php endforeach; endforeach; ?>
<p class="pie">Precios y disponibilidad sujetos a confirmación.</p></body></html><?php
$html = ob_get_clean();
$output = tempnam(sys_get_temp_dir(), 'dulces_pdf_');
if ($output === false) { http_response_code(500); exit('No se pudo generar el PDF.'); }
$process = proc_open([$executable, '--quiet', '--disable-javascript', '--disable-local-file-access', '--encoding', 'UTF-8', '--page-size', 'A4', '-', $output], [0=>['pipe','r'], 1=>['file', '/dev/null', 'w'], 2=>['file', '/dev/null', 'w']], $pipes);
if (!is_resource($process)) { unlink($output); http_response_code(500); exit('No se pudo generar el PDF.'); }
fwrite($pipes[0], $html);
fclose($pipes[0]);
$status = proc_close($process);
if ($status !== 0 || !is_file($output) || filesize($output) === 0) {
    unlink($output);
    http_response_code(500);
    exit('No se pudo generar el PDF. Inténtalo de nuevo.');
}
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="catalogo-dulces.pdf"');
header('Content-Length: ' . filesize($output));
header('X-Content-Type-Options: nosniff');
readfile($output);
unlink($output);
