<?php
// Mantener los enlaces al nombre anterior.
header('Location: rmt.php' . ($_GET ? '?' . http_build_query($_GET) : ''), true, 302);
exit;
