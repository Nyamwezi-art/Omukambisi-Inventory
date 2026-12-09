<?php
/** Shared local database connection. */
require_once __DIR__ . '/../config/config.php';

mysqli_report(MYSQLI_REPORT_OFF);
$conn = null;
$lastError = '';
$candidate = mysqli_init();
mysqli_options($candidate, MYSQLI_OPT_CONNECT_TIMEOUT, 3);
if (@mysqli_real_connect($candidate, DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT)) {
    $conn = $candidate;
} else {
    $lastError = mysqli_connect_error();
}

if (!$conn) {
    http_response_code(500);
    exit('<div style="font-family:Arial,sans-serif;margin:2rem;max-width:700px">'
        . '<h2>Omukambisi database connection failed</h2>'
        . '<p>Start the Omukambisi local database, then refresh this page.</p>'
        . '<p><small>Error: ' . htmlspecialchars($lastError) . '</small></p></div>');
}

$conn->set_charset('utf8mb4');
