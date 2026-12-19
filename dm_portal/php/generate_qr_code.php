<?php

declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/QRCode.php';

auth_require_roles(['admin', 'management', 'teacher'], false);

$data = (string)($_GET['data'] ?? '');
if ($data === '' || strlen($data) > 512) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Invalid or missing data parameter');
}

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$qr = new QRCode($data, 300);
echo $qr->generate();
