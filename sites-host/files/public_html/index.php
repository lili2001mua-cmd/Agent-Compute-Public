<?php
$host = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
if ($host === 'switch.stylistcrm.ir') {
    require __DIR__ . '/switch.php';
    exit;
}
http_response_code(404);
