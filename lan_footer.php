<?php
// Menú LAN en las páginas que todavía no incluían el menú compartido.
require_once __DIR__ . '/red_local.php';
if (palweb_solo_lan()) {
    include_once __DIR__ . '/menu_master.php';
}
