<?php
// Indicador común del modo del servidor, sin consultas ni recursos externos.
require_once __DIR__ . '/red_local.php';

function palweb_lan_badge_assets(): void
{
    static $incluido = false;
    if ($incluido || !palweb_solo_lan()) return;
    $incluido = true;
    echo '<style id="palweb-lan-mode-style">';
    readfile(__DIR__ . '/assets/css/lan-mode.css');
    echo '</style>';
}

function palweb_lan_badge_render(string $variante = ''): void
{
    if (!palweb_solo_lan()) return;
    palweb_lan_badge_assets();
    $clase = $variante === 'pos' ? ' palweb-lan-indicator--pos' : '';
    echo '<span class="palweb-lan-indicator' . $clase . '" data-lan-indicator>'
        . '<svg viewBox="0 0 40 32" width="36" height="30" aria-hidden="true" focusable="false">'
        . '<path d="M20 12v8M6 20h28M6 20v4m14-4v4m14-4v4" fill="none" stroke="currentColor" stroke-width="3"/>'
        . '<rect x="12" y="1" width="16" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="3"/>'
        . '<rect x="1" y="24" width="10" height="6" rx="1" fill="currentColor"/>'
        . '<rect x="15" y="24" width="10" height="6" rx="1" fill="currentColor"/>'
        . '<rect x="29" y="24" width="10" height="6" rx="1" fill="currentColor"/>'
        . '</svg><span class="palweb-lan-label"><strong>MODO LAN</strong>'
        . ($variante === 'pos'
            ? '<small data-lan-server role="status">Comprobando el servidor LAN…</small>'
            : '')
        . '</span></span>';
}
